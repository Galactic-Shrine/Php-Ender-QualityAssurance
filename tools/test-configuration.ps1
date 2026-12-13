[CmdletBinding()]
param([string] $Php84Directory = '', [string] $Php84ScanDirectory = '', [switch] $DemosOnly)

# Synthetic schemas on a disposable container only; never reads an application's environment.
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$qaRoot = Split-Path $PSScriptRoot -Parent
$run = [Guid]::NewGuid().ToString('N').Substring(0, 12)
$report = Join-Path $qaRoot "var/configuration-$run"
$container = $null
$variables = @('MYSQL_ROOT_PASSWORD', 'MYSQL_PWD', 'PHP_INI_SCAN_DIR', 'ENDER_TEST_CONFIG_MYSQL_HOST',
    'ENDER_TEST_CONFIG_MYSQL_PORT', 'ENDER_TEST_CONFIG_MYSQL_DATABASE', 'ENDER_TEST_CONFIG_MYSQL_BUSINESS_DATABASE', 'ENDER_TEST_CONFIG_MYSQL_USER', 'ENDER_TEST_CONFIG_MYSQL_PASSWORD',
    'DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASSWORD', 'ENDER_TEST_APP_DATABASE', 'ENDER_TEST_APPLICATION_SOURCE')
$saved = @{}
foreach ($name in $variables) { $saved[$name] = [Environment]::GetEnvironmentVariable($name, 'Process') }
$location = Get-Location
$results = [Collections.Generic.List[object]]::new()
$success = $false
$cleanup = $true
function Docker-Checked([string[]] $Arguments) {
    $output = @(& docker @Arguments 2>&1)
    if ($LASTEXITCODE -ne 0) { throw ('Isolated Docker operation failed: ' + $Arguments[0]) }
    return ($output -join "`n").Trim()
}
function Test-Secret {
    $bytes = New-Object byte[] 32
    $random = [Security.Cryptography.RandomNumberGenerator]::Create()
    try { $random.GetBytes($bytes) } finally { $random.Dispose() }
    return ([BitConverter]::ToString($bytes)).Replace('-', '').ToLowerInvariant()
}
try {
    New-Item -ItemType Directory -Path $report | Out-Null
    Set-Location -LiteralPath $qaRoot
    $env:MYSQL_ROOT_PASSWORD = Test-Secret
    $env:MYSQL_PWD = $env:MYSQL_ROOT_PASSWORD
    $env:ENDER_TEST_CONFIG_MYSQL_PASSWORD = Test-Secret
    $container = Docker-Checked @('run', '--detach', '--rm', '--pull=never', '--name', "ender-config-$run", '--label', "ender.config-test=$run",
        '--publish', '127.0.0.1::3306', '--tmpfs', '/var/lib/mysql', '--env', 'MYSQL_ROOT_PASSWORD', 'mysql:8.4')
    Write-Output 'Waiting for the isolated MySQL server.'
    $deadline = [DateTime]::UtcNow.AddSeconds(150)
    do {
        & docker exec --env MYSQL_PWD $container mysqladmin --protocol=tcp --host=127.0.0.1 --user=root ping --silent 2>&1 | Out-Null
        if ($LASTEXITCODE -eq 0) { break }
        if ([DateTime]::UtcNow -gt $deadline) { throw 'Isolated MySQL startup timed out.' }
        Start-Sleep -Seconds 2
    } while ($true)
    $env:ENDER_TEST_CONFIG_MYSQL_HOST = '127.0.0.1'
    $env:ENDER_TEST_CONFIG_MYSQL_PORT = (Docker-Checked @('port', $container, '3306/tcp')).Split(':')[-1]
    $env:ENDER_TEST_CONFIG_MYSQL_USER = 'ender_config_test'
    $runtimes = @(@{ executable = 'php'; arguments = @(); scan = $saved['PHP_INI_SCAN_DIR'] })
    if ($Php84Directory -ne '') {
        $runtimes += @{ executable = Join-Path $Php84Directory 'php.exe'; arguments = @('-c', (Join-Path $Php84Directory 'php.ini')); scan = $Php84ScanDirectory }
    }
    $index = 0
    foreach ($runtime in $runtimes) {
        $index++
        $env:ENDER_TEST_CONFIG_MYSQL_DATABASE = "ender_test_config_${run}_$index"
        $env:ENDER_TEST_CONFIG_MYSQL_BUSINESS_DATABASE = "ender_test_business_${run}_$index"
        $sql = "CREATE DATABASE $env:ENDER_TEST_CONFIG_MYSQL_DATABASE CHARACTER SET utf8mb4;"
        $sql += "CREATE DATABASE $env:ENDER_TEST_CONFIG_MYSQL_BUSINESS_DATABASE CHARACTER SET utf8mb4;"
        $sql += "CREATE USER IF NOT EXISTS 'ender_config_test'@'%' IDENTIFIED BY '$env:ENDER_TEST_CONFIG_MYSQL_PASSWORD';"
        $sql += "GRANT ALL ON $env:ENDER_TEST_CONFIG_MYSQL_DATABASE.* TO 'ender_config_test'@'%';"
        $sql += "GRANT ALL ON $env:ENDER_TEST_CONFIG_MYSQL_BUSINESS_DATABASE.* TO 'ender_config_test'@'%';"
        $sql | & docker exec -i --env MYSQL_PWD $container mysql --user=root 2>&1 | Out-Null
        if ($LASTEXITCODE -ne 0) { throw 'Could not provision the isolated configuration schema.' }
        $sql = $null
        [Environment]::SetEnvironmentVariable('PHP_INI_SCAN_DIR', $runtime.scan, 'Process')
        $arguments = $runtime.arguments
        $version = & $runtime.executable @arguments -r 'echo PHP_VERSION;'
        $suites = @('configuration', 'all')
        if ($DemosOnly) { $suites = @() }
        foreach ($suite in $suites) {
            $junit = Join-Path $report "php-$version-$suite.xml"
            $arguments = @($runtime.arguments) + @('vendor/bin/phpunit', '--configuration', 'phpunit.xml', '--do-not-record-test-run-history', '--log-junit', $junit)
            if ($suite -eq 'configuration') {
                $arguments += @('--filter', 'SqlProfileStoreTest|SqlConfigurationStoreTest|DatabaseProfileTest|ConfigurationCacheTest|SqlConfigurationCacheTest|AttributeRoutingTest|ServiceDiscoveryTest|OfficialRecipeCoverageTest|DevelopmentErrorsTest|DevToolTest|testMysqlStoresAndReloadsCompleteConfiguration|testMysqlRecipeLifecycleAndProfileStorage', '--fail-on-skipped')
            }
            Write-Output "Validating $suite on PHP $version."
            & $runtime.executable @arguments
            $code = $LASTEXITCODE
            [xml] $xml = Get-Content -LiteralPath $junit -Raw
            $totals = $xml.SelectSingleNode('/testsuites/testsuite')
            $result = [ordered]@{ php = $version; suite = $suite; exitCode = $code }
            foreach ($attribute in @('tests', 'assertions', 'failures', 'errors', 'skipped')) { $result[$attribute] = [int]$totals.GetAttribute($attribute) }
            $results.Add($result)
            if ($code -ne 0) { throw "Validation failed on PHP $version ($suite)." }
        }
        $env:DB_HOST = $env:ENDER_TEST_CONFIG_MYSQL_HOST
        $env:DB_PORT = $env:ENDER_TEST_CONFIG_MYSQL_PORT
        $env:DB_USER = $env:ENDER_TEST_CONFIG_MYSQL_USER
        $env:DB_PASSWORD = $env:ENDER_TEST_CONFIG_MYSQL_PASSWORD
        $env:ENDER_TEST_APP_DATABASE = $env:ENDER_TEST_CONFIG_MYSQL_DATABASE
        $env:ENDER_TEST_APPLICATION_SOURCE = Join-Path (Split-Path $qaRoot -Parent) 'Php-Ender-Application'
        foreach ($demo in @('MySQL', 'SQLite')) {
            $demoTest = Join-Path (Split-Path $qaRoot -Parent) ("『Aide』 Demo/Php-Ender-Demo$demo/tests/database.php")
            $arguments = @($runtime.arguments) + @($demoTest, '--tables')
            & $runtime.executable @arguments
            $code = $LASTEXITCODE
            $results.Add([ordered]@{ php=$version; suite="demo-$demo-tables"; exitCode=$code })
            if ($code -ne 0) { throw "Structured demo failed on PHP $version ($demo)." }
        }
    }
    $success = $true
} finally {
    if ($null -ne $container) {
        try {
            $inspection = Docker-Checked @('inspect', $container) | ConvertFrom-Json
            $owner = $inspection[0].Config.Labels.'ender.config-test'
            if ($owner -ne $run) { throw 'Container ownership mismatch.' }
            Docker-Checked @('rm', '--force', $container) | Out-Null
        } catch { $cleanup = $false; Write-Warning 'Isolated container cleanup requires inspection.' }
    }
    foreach ($name in $variables) { [Environment]::SetEnvironmentVariable($name, $saved[$name], 'Process') }
    Set-Location -LiteralPath $location.Path
    $summary = [ordered]@{ testsSuccessful = $success; cleanupSuccessful = $cleanup; syntheticOnly = $true; results = @($results.ToArray()) }
    [IO.File]::WriteAllText((Join-Path $report 'summary.json'), (ConvertTo-Json $summary -Depth 6), [Text.UTF8Encoding]::new($false))
    Write-Output "Validation report: $report"
}
if (!$cleanup) { throw 'The isolated container was not cleaned up.' }
