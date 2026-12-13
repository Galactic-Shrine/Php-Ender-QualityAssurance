<?php
declare(strict_types=1);

use Composer\InstalledVersions;
use GalacticShrine\Ender\Application\Bootstrap;
use GalacticShrine\Ender\Recipes\RecipeRepository;
use PHPUnit\Framework\TestCase;

final class ComposerRecipesTest extends TestCase
{
    private string $Root;
    private const Seed = ['schema' => 1, 'parameters' => [], 'modules' => [], 'services' => [], 'commands' => [], 'routes' => []];

    protected function setUp(): void
    {
        $this->Root = sys_get_temp_dir() . '/ender-recipes-' . bin2hex(random_bytes(8));
        mkdir($this->Root, 0700);
    }

    protected function tearDown(): void
    {
        self::DeleteTree($this->Root);
    }

    public function testOfficialCatalogResolvesAllIndexedVersionsAgainstCurrentPackages(): void
    {
        $Catalog = new RecipeRepository(dirname(__DIR__, 2) . '/Php-Ender-RecipesOfficial', true);
        $Packages = [];
        foreach (InstalledVersions::getInstalledPackages() as $Name) {
            $Packages[$Name] = InstalledVersions::getVersion($Name);
        }
        self::assertGreaterThanOrEqual(10, count($Catalog->List()));
        foreach ($Catalog->List() as $Entry) {
            $Recipe = $Catalog->Load($Entry['name'], $Entry['version'], $Packages);
            self::assertSame($Entry['version'], $Recipe['manifest']['version']);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $Recipe['checksum']);
            self::assertSame('official', $Recipe['channel']);
        }
    }

    public function testComposerReconcilesAndHonorsExecutionOptions(): void
    {
        $Project = $this->Root . '/project';
        $Manifest = $this->Project($Project);
        $Manifest['require'] = ['ender/composer-extension' => '^0.1', 'ender/devtool-doctrine' => '^0.1'];
        $this->Json($Project . '/composer.json', $Manifest);
        $this->Composer($Project, ['install', '--dry-run']);
        self::assertFileDoesNotExist($Project . '/ender.lock');
        self::assertDirectoryDoesNotExist($Project . '/var');
        $this->Composer($Project, ['install', '--no-plugins']);
        self::assertDirectoryDoesNotExist($Project . '/var');
        $this->Composer($Project, ['install', '--no-scripts']);
        self::assertDirectoryDoesNotExist($Project . '/var');
        $this->Composer($Project, ['install', '--download-only']);
        self::assertDirectoryDoesNotExist($Project . '/var');

        $Catalog = new RecipeRepository(dirname(__DIR__, 2) . '/Php-Ender-RecipesOfficial', true);
        $Historical = $Catalog->Load('ender/devtool', '0.1.0', ['ender/devtool' => '0.1.0']);
        $HistoricalDoctrine = $Catalog->Load('ender/devtool-doctrine', '0.1.0', ['ender/devtool-doctrine' => '0.1.0']);
        $this->Json($Project . '/ender.lock', ['schema' => 1, 'recipes' => [
            'ender/devtool' => ['version' => '0.1.0', 'channel' => 'official', 'checksum' => $Historical['checksum']],
            'ender/devtool-doctrine' => ['version' => '0.1.0', 'channel' => 'official', 'checksum' => $HistoricalDoctrine['checksum']],
        ]]);
        $this->Composer($Project, ['install']);
        $Lock = $this->Lock($Project);
        self::assertSame('0.1.0', $Lock['ender/devtool']['version']);
        self::assertSame('0.1.0', $Lock['ender/devtool-doctrine']['version']);
        $Before = file_get_contents($Project . '/ender.lock');
        $this->Composer($Project, ['install']);
        $this->Composer($Project, ['update', '--dry-run']);
        $this->Composer($Project, ['update', '--no-install']);
        self::assertSame($Before, file_get_contents($Project . '/ender.lock'));
        $this->Composer($Project, ['update']);
        self::assertSame('0.2.0', $this->Lock($Project)['ender/devtool']['version']);
        self::assertSame('0.2.0', $this->Lock($Project)['ender/devtool-doctrine']['version']);
        $this->Composer($Project, ['remove', 'ender/devtool-doctrine']);
        self::assertSame([], $this->Lock($Project));

        $this->Composer($Project, ['require', 'ender/recipes-contrib:^0.1', 'community/welcome:^0.1']);
        self::assertFileDoesNotExist($Project . '/resources/welcome.txt');
        $Manifest = json_decode(file_get_contents($Project . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $Manifest['extra']['ender-recipes']['allow-contrib'] = ['community/welcome'];
        $this->Json($Project . '/composer.json', $Manifest);
        $this->Composer($Project, ['install']);
        self::assertSame('contrib', $this->Lock($Project)['community/welcome']['channel']);
        self::assertFileExists($Project . '/resources/welcome.txt');
        $Original = file_get_contents($Project . '/resources/welcome.txt');
        file_put_contents($Project . '/resources/welcome.txt', 'Local customization');
        $Failure = $this->Composer($Project, ['remove', 'community/welcome'], false);
        self::assertStringContainsString('edited', $Failure);
        self::assertSame('Local customization', file_get_contents($Project . '/resources/welcome.txt'));
        self::assertArrayHasKey('community/welcome', $this->Lock($Project));
        file_put_contents($Project . '/resources/welcome.txt', $Original);
        $this->Composer($Project, ['install']);
        self::assertFileDoesNotExist($Project . '/resources/welcome.txt');
        self::assertSame([], $this->Lock($Project));
    }

    public function testCreateProjectActivatesTheExtensionOnFirstInstallation(): void
    {
        $Source = $this->Root . '/source';
        $Manifest = $this->Project($Source);
        $Manifest['name'] = 'test/recipe-skeleton';
        $Manifest['version'] = '1.0.0';
        $Manifest['type'] = 'project';
        $Manifest['require'] = ['ender/composer-extension' => '^0.1', 'ender/devtool' => '^0.1'];
        $this->Json($Source . '/composer.json', $Manifest);
        $Repository = json_encode(['type' => 'path', 'url' => $Source, 'options' => ['symlink' => false]], JSON_THROW_ON_ERROR);
        $this->Composer($this->Root, ['create-project', '--repository=' . $Repository, 'test/recipe-skeleton', 'created', '1.0.0']);
        self::assertSame('0.2.0', $this->Lock($this->Root . '/created')['ender/devtool']['version']);
        self::assertDirectoryDoesNotExist($Source . '/var');
    }

    public function testComposerReconcilesNewOfficialServicesWithoutActivatingApplicationPolicy(): void
    {
        $Project = $this->Root . '/presets';
        $Manifest = $this->Project($Project);
        $Manifest['require'] = ['ender/composer-extension' => '^0.1'];
        $this->Json($Project . '/composer.json', $Manifest);
        $this->Composer($Project, ['install']);
        self::assertFileDoesNotExist($Project . '/ender.lock');

        $Requested = ['ender/http-session', 'ender/http-security', 'ender/doctrine-console', 'ender/rate-limiter'];
        $this->Composer($Project, ['require', ...$Requested]);
        $Lock = $this->Lock($Project);
        self::assertEqualsCanonicalizing([...$Requested, 'ender/session', 'ender/security-csrf'], array_keys($Lock));
        self::assertFileDoesNotExist($Project . '/var/storage/sessions');
        $Contents = file_get_contents($Project . '/ender.lock');
        $this->Composer($Project, ['update']);
        self::assertSame($Contents, file_get_contents($Project . '/ender.lock'));
        $this->Composer($Project, ['remove', ...$Requested]);
        self::assertSame([], $this->Lock($Project));
    }

    public function testComposerRecipesUseTheStructuredSqliteLedger(): void
    {
        $Project = $this->Root . '/sqlite';
        $Manifest = $this->Project($Project);
        $Manifest['require'] = ['ender/composer-extension' => '^0.1', 'ender/devtool' => '^0.1', 'ender/doctrine-dbal' => '^0.1'];
        $this->Json($Project . '/composer.json', $Manifest);
        file_put_contents($Project . '/.env', "ENDER_CONFIG_BACKEND=sqlite\nENDER_CONFIG_LAYOUT=tables\n");
        $Database = $Project . '/var/storage/config.sqlite';
        $Bootstrap = new Bootstrap($Project, 'dev', 'sqlite', 'application', $Database, ['driver' => 'pdo_sqlite', 'path' => $Database], Layout: 'tables');
        $Storage = $Bootstrap->Open(true);
        try {
            $Storage->Initialize();
            $Storage->Store->Save('application', 0, self::Seed);
        } finally { $Storage->Close(); }
        $this->Composer($Project, ['install']);
        $Connection = new PDO('sqlite:' . $Database);
        self::assertSame(1, (int) $Connection->query('SELECT COUNT(*) FROM package_recipes')->fetchColumn());
        self::assertSame(0, (int) $Connection->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'ender_documents'")->fetchColumn());
        $Connection = null;
        $this->Composer($Project, ['remove', 'ender/devtool']);
        $Connection = new PDO('sqlite:' . $Database);
        self::assertSame(0, (int) $Connection->query('SELECT COUNT(*) FROM package_recipes')->fetchColumn());
    }

    public function testComposerKeepsRecipePinAcrossPatchesAndUpdatesItOnSeriesChange(): void
    {
        require_once __DIR__ . '/Support/SeriesCatalog.php';
        $Project = $this->Root . '/series-app';
        $Catalog = $this->Root . '/series-catalog';
        $Package = SeriesCatalog::PACKAGE;
        $Dependency = SeriesCatalog::DEPENDENCY;
        $History = SeriesCatalog::Write($Catalog);
        $Manifest = $this->Project($Project);
        $Manifest['require'] = ['ender/composer-extension' => '^0.1'];
        $Versions = array_map(static fn(string $Version): array => [
            'name' => $Package, 'version' => $Version, 'type' => 'metapackage', 'require' => [$Dependency => '^3.1'],
        ], ['1.2.3', '1.2.4', '1.3.0', '1.4.0']);
        $Versions[] = ['name' => $Dependency, 'version' => '3.1.3', 'type' => 'metapackage'];
        array_unshift($Manifest['repositories'], self::Repository('ender/recipes-official', $Catalog, '0.1.0'),
            ['type' => 'package', 'package' => $Versions]);
        $this->Json($Project . '/composer.json', $Manifest);

        $this->Composer($Project, ['require', $Package . ':1.2.3']);
        self::assertSame('0.1.0', $this->Lock($Project)[$Package]['version']);
        self::assertSame($History[$Package . '/0.1.0']['sha256'], $this->Lock($Project)[$Package]['checksum']);
        $Pin = file_get_contents($Project . '/ender.lock');
        $this->Composer($Project, ['require', $Package . ':1.2.4']);
        self::assertSame($Pin, file_get_contents($Project . '/ender.lock'));
        $this->Composer($Project, ['require', $Package . ':1.3.0']);
        self::assertSame('0.2.0', $this->Lock($Project)[$Package]['version']);
        self::assertSame($History[$Package . '/0.2.0']['sha256'], $this->Lock($Project)[$Package]['checksum']);
        $NewPin = file_get_contents($Project . '/ender.lock');
        $Failure = $this->Composer($Project, ['require', $Package . ':1.4.0'], false);
        self::assertStringContainsString('No compatible version of recipe', $Failure);
        self::assertSame($NewPin, file_get_contents($Project . '/ender.lock'));
    }

    private function Project(string $Root): array
    {
        mkdir($Root . '/resources', 0700, true);
        $this->Json($Root . '/resources/configuration.json', self::Seed);
        file_put_contents($Root . '/.env', "ENDER_CONFIG_BACKEND=json\n");
        $Repositories = [];
        foreach (InstalledVersions::getInstalledPackages() as $Name) {
            if (!str_starts_with($Name, 'ender/') && !str_starts_with($Name, 'galactic-shrine/') && !in_array($Name, ['composer/semver'], true)) { continue; }
            if ($Name === 'ender/plugins' || ($Path = InstalledVersions::getInstallPath($Name)) === null) { continue; }
            $Repositories[] = self::Repository($Name, str_replace('\\', '/', realpath($Path)), InstalledVersions::getPrettyVersion($Name));
        }
        foreach (['ComposerExtension' => 'composer-extension', 'RecipesOfficial' => 'recipes-official', 'RecipesContrib' => 'recipes-contrib'] as $Directory => $Name) {
            $Repositories[] = self::Repository('ender/' . $Name, dirname(__DIR__, 2) . '/Php-Ender-' . $Directory, '0.1.0');
        }
        // Distinct local package identity. The real community catalog still supplies its fixture recipe.
        $Repositories[] = ['type' => 'package', 'package' => ['name' => 'community/welcome', 'version' => '0.1.0', 'type' => 'metapackage']];
        foreach (InstalledVersions::getInstalledPackages() as $Name) {
            if (!preg_match('~^(doctrine|psr|symfony)/~', $Name) || ($Path = InstalledVersions::getInstallPath($Name)) === null) { continue; }
            $Repositories[] = self::Repository($Name, str_replace('\\', '/', realpath($Path)), InstalledVersions::getPrettyVersion($Name));
        }
        $Repositories[] = ['packagist.org' => false];
        return [
            'name' => 'test/recipe-app', 'repositories' => $Repositories,
            'config' => ['allow-plugins' => ['ender/composer-extension' => true]],
            'extra' => ['ender-recipes' => ['initialize' => 'resources/configuration.json']],
        ];
    }

    private static function Repository(string $Name, string $Path, string $Version): array
    {
        return ['type' => 'path', 'url' => $Path, 'options' => ['versions' => [$Name => $Version], 'reference' => 'config', 'symlink' => false]];
    }

    private function Lock(string $Project): array
    {
        return json_decode(file_get_contents($Project . '/ender.lock'), true, flags: JSON_THROW_ON_ERROR)['recipes'];
    }

    private function Json(string $Path, array $Data): void
    {
        file_put_contents($Path, json_encode($Data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    private function Composer(string $Project, array $Arguments, bool $Success = true): string
    {
        $Phar = getenv('ENDER_TEST_COMPOSER_PHAR');
        if ($Phar === false || !is_file($Phar)) { self::markTestSkipped('Set ENDER_TEST_COMPOSER_PHAR to run isolated Composer operations.'); }
        $Log = $this->Root . '/composer.log';
        $Environment = getenv();
        $Environment['COMPOSER_HOME'] = $this->Root . '/composer-home';
        $Environment['COMPOSER_CACHE_DIR'] = $this->Root . '/composer-cache';
        $Environment['COMPOSER_DISABLE_NETWORK'] = '1';
        $Environment['COMPOSER_ALLOW_SUPERUSER'] = '1';
        $Environment['COMPOSER_ROOT_VERSION'] = '1.0.0';
        $Process = proc_open([PHP_BINARY, $Phar, ...$Arguments, '--no-interaction', '--no-ansi'],
            [0 => ['pipe', 'r'], 1 => ['file', $Log, 'w'], 2 => ['redirect', 1]], $Pipes, $Project, $Environment);
        self::assertIsResource($Process);
        fclose($Pipes[0]);
        $Code = proc_close($Process);
        $Output = file_get_contents($Log);
        if ($Success) { self::assertSame(0, $Code, $Output); }
        else { self::assertNotSame(0, $Code, $Output); }
        return $Output;
    }

    private static function DeleteTree(string $Root): void
    {
        foreach (new FilesystemIterator($Root, FilesystemIterator::SKIP_DOTS) as $Entry) {
            $Path = $Entry->getPathname();
            if (is_link($Path) || ($Entry->isDir() && realpath($Path) !== realpath(dirname($Path)) . DIRECTORY_SEPARATOR . basename($Path))) {
                if (PHP_OS_FAMILY !== 'Windows' || !@rmdir($Path)) { unlink($Path); }
            } elseif ($Entry->isDir()) { self::DeleteTree($Path); }
            else { unlink($Path); }
        }
        rmdir($Root);
    }
}
