<?php

declare(strict_types=1);

use GalacticShrine\Ender\Application\Kernel;
use GalacticShrine\Ender\Asset\{AssetException, AssetPublisher};
use GalacticShrine\Ender\Console\Output\BufferedOutput;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\withTmp;

final class AssetPublicationTest extends TestCase
{
    public function testPublicationRollbackAndApprovedCleanupThroughHttp(): void
    {
        withTmp(function (string $Root): void {
            $FirstCss = 'main{background:url("../Images/Worldmap_location.svg#FR")}';
            $NextCss = $FirstCss . 'main{color:#222}';
            $this->Fixture($Root, [
                'config/packages/assets.json' => json_encode([
                    'application' => ['CSS' => 'assets/CSS', 'Images' => 'assets/Images', 'JSON' => 'assets/JSON', 'JS' => 'assets/JS'],
                    'vendor' => ['MapUi' => 'node_modules/@demo/mapui/dist'],
                    'exclude' => ['JS/Draft.js', 'Vendor/MapUi/Examples/'],
                ], JSON_THROW_ON_ERROR),
                'assets/CSS/home.css' => $FirstCss,
                'assets/CSS/Authoring.scss' => 'main{}',
                'assets/CSS/Hidden.php.css' => '<?php exit;',
                'assets/Images/Worldmap_location.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><path id="FR"/></svg>',
                'assets/JSON/language-countries.json' => '{"fr":["FR"]}',
                'assets/JS/language-map.js' => 'fetch("/JSON/language-countries.json")',
                'assets/JS/Draft.js' => 'void 0',
                'node_modules/@demo/mapui/dist/Styles/Map.css' => '@font-face{src:url("../Fonts/Map.woff2")}',
                'node_modules/@demo/mapui/dist/Fonts/Map.woff2' => 'local-font-fixture',
                'node_modules/@demo/mapui/dist/Examples/demo.js' => 'void 0',
                'node_modules/@demo/mapui/dist/bootstrap.php' => '<?php exit;',
                'public/Images/Manual.svg' => '<svg/>',
                'templates/Home.odyssey' => '<link href="{{ "CSS/home.css" | asset }}">',
            ]);

            [, $Install] = $this->Command($Root, ['assets:install']);
            self::assertStringContainsString('Assets staged: 6', $Install);
            self::assertFileExists($Root . '/var/storage/assets/installed.json');
            self::assertFileDoesNotExist($Root . '/public/CSS/home.css');
            $First = $this->Release($Root, 'publish');
            self::assertSame($First, $this->Release($Root, 'publish'));
            $OldUrl = '/CSS/home.' . hash('sha256', $FirstCss) . '.css';

            file_put_contents($Root . '/assets/CSS/home.css', $NextCss);
            file_put_contents($Root . '/assets/JSON/language-countries.json', '{"fr":["FR","BE"]}');
            $this->Command($Root, ['assets:install']);
            $Next = $this->Release($Root, 'publish');
            self::assertNotSame($First, $Next);
            $NewUrl = '/CSS/home.' . hash('sha256', $NextCss) . '.css';
            self::assertSame($Next, $this->Release($Root, 'publish'));
            self::assertCount(2, glob($Root . '/public/CSS/home.*.css'));

            $Autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
            $this->Fixture($Root, ['public/index.php' => '<?php require ' . $Autoload . ';' . <<<'PHP'

$project = dirname(__DIR__);
$web = \GalacticShrine\Ender\WebAppBundle\WebAppFactory::Create($project, $project . '/templates', LoadDotEnv: false);
$web->Router()->Add(['GET'], '/', fn () => $web->View('Home.odyssey'));
try { $web->Handle(\GalacticShrine\Ender\HttpFoundation\Request::FromGlobals())->Send(); }
finally { $web->Terminate(); }
PHP]);
            $this->WithServer($Root, function (string $Url) use ($Root, $First, $Next, $OldUrl, $NewUrl, $FirstCss, $NextCss): void {
                self::assertSame('<link href="' . $NewUrl . '">', $this->Get($Url . '/'));
                self::assertSame($FirstCss, $this->Get($Url . $OldUrl));
                self::assertSame($NextCss, $this->Get($Url . $NewUrl, MediaType: 'text/css'));
                self::assertStringContainsString('id="FR"', $this->Get($Url . '/Images/Worldmap_location.svg', MediaType: 'image/svg+xml'));
                self::assertSame(['fr' => ['FR', 'BE']],
                    json_decode($this->Get($Url . '/JSON/language-countries.json', MediaType: 'application/json'), true));
                self::assertSame('fetch("/JSON/language-countries.json")', $this->Get($Url . '/JS/language-map.js'));
                self::assertSame('@font-face{src:url("../Fonts/Map.woff2")}', $this->Get($Url . '/Vendor/MapUi/Styles/Map.css'));
                self::assertSame('local-font-fixture', $this->Get($Url . '/Vendor/MapUi/Fonts/Map.woff2'));
                foreach (['/CSS/Authoring.scss', '/CSS/Hidden.php.css', '/JS/Draft.js', '/Vendor/MapUi/Examples/demo.js',
                    '/Vendor/MapUi/bootstrap.php', '/var/storage/assets/releases.json', '/assets/styles/home.css'] as $Hidden) {
                    $this->Get($Url . $Hidden, 404);
                }

                self::assertSame($First, $this->Release($Root, 'restore', $First));
                self::assertSame('<link href="' . $OldUrl . '">', $this->Get($Url . '/'));
                self::assertSame(['fr' => ['FR']], json_decode($this->Get($Url . '/JSON/language-countries.json'), true));
                self::assertSame($Next, $this->Release($Root, 'restore', $Next));

                [, $Preview] = $this->Command($Root, ['assets:prune', '--oldest=10']);
                self::assertStringContainsString($First, $Preview);
                self::assertStringContainsString($OldUrl, $Preview);
                self::assertStringNotContainsString($Next, $Preview);
                self::assertStringNotContainsString('Map.css', $Preview);
                $OldSnapshot = $Root . '/var/storage/assets/blobs/' . hash('sha256', $FirstCss);
                $SharedSnapshot = $Root . '/var/storage/assets/blobs/' . hash('sha256', 'local-font-fixture');
                self::assertFileExists($OldSnapshot);
                self::assertSame($FirstCss, $this->Get($Url . $OldUrl));
                $this->Command($Root, ['assets:prune', '--oldest=10', '--confirm=wrong'], Expected: 1);
                self::assertSame($FirstCss, $this->Get($Url . $OldUrl));
                self::assertSame(1, preg_match('/--confirm=([a-f0-9]{64})/', $Preview, $Match));
                $this->Command($Root, ['assets:prune', '--oldest=10', '--confirm=' . $Match[1]]);
                self::assertFileDoesNotExist($OldSnapshot);
                self::assertFileExists($SharedSnapshot);
                $this->Get($Url . $OldUrl, 404);
                self::assertSame($NextCss, $this->Get($Url . $NewUrl));
                self::assertSame('<svg/>', $this->Get($Url . '/Images/Manual.svg'));
                self::assertStringContainsString('id="FR"', $this->Get($Url . '/Images/Worldmap_location.svg'));
                self::assertDirectoryDoesNotExist($Root . '/public/assets');
            });
        });
    }

    public function testUnsafeDestinationsDoNotReplaceAnUnmanagedFileOrChangeTheIndex(): void
    {
        withTmp(function (string $Root): void {
            $this->Fixture($Root, [
                'assets/CSS/home.css' => 'main{}',
                'assets/Images/Map.svg' => '<svg/>',
                'public/Images/Map.svg' => 'unmanaged',
            ]);
            $Assets = new AssetPublisher($Root);
            self::assertSame(2, $Assets->Install());
            try {
                $Assets->Publish();
                self::fail('An unmanaged collision must stop the publication.');
            } catch (AssetException) {
                self::assertSame([], $Assets->Urls());
                self::assertSame('unmanaged', file_get_contents($Root . '/public/Images/Map.svg'));
                self::assertDirectoryDoesNotExist($Root . '/public/CSS');
            }

            $this->Fixture($Root, ['config/packages/assets.json' => '{"application":{"CSS":"assets/css"}}']);
            try {
                $Assets->Install();
                self::fail('A mis-cased source must be rejected on Windows too.');
            } catch (AssetException) {
                self::assertSame([], $Assets->Urls());
            }
            $this->Fixture($Root, ['config/packages/assets.json' => '{"vendor":{"../outside":"assets/CSS"}}']);
            $this->expectException(AssetException::class);
            $Assets->Install();
        });
    }

    private function Fixture(string $Root, array $Files): void
    {
        foreach ($Files as $Name => $Content) {
            $Path = $Root . '/' . $Name;
            if (!is_dir(dirname($Path))) {
                mkdir(dirname($Path), 0700, true);
            }
            file_put_contents($Path, $Content);
        }
    }

    private function Command(string $Root, array $Arguments, int $Expected = 0): array
    {
        $Output = new BufferedOutput();
        $Code = (new Kernel($Root))->Console($Arguments, $Output);
        self::assertSame($Expected, $Code, $Output->GetStderr());
        return [$Code, $Output->GetStdout()];
    }

    private function Release(string $Root, string $Action, string ...$Args): string
    {
        [, $Output] = $this->Command($Root, ['assets:' . $Action, ...$Args]);
        self::assertSame(1, preg_match('/Asset release: ([a-f0-9]{64})/', $Output, $Match), $Output);
        return $Match[1];
    }

    private function WithServer(string $Root, Closure $Test): void
    {
        $Socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($Socket);
        $Address = stream_socket_get_name($Socket, false);
        fclose($Socket);
        $Log = $Root . '/http.log';
        $Server = proc_open([PHP_BINARY, '-S', $Address, '-t', $Root . '/public'], [
            0 => ['pipe', 'r'], 1 => ['file', $Log, 'a'], 2 => ['redirect', 1],
        ], $Pipes, $Root);
        self::assertIsResource($Server);
        fclose($Pipes[0]);
        try {
            for ($Attempt = 0; $Attempt < 100; ++$Attempt) {
                $Connection = @stream_socket_client('tcp://' . $Address, timeout: 0.1);
                if ($Connection !== false) {
                    fclose($Connection);
                    $Test('http://' . $Address);
                    return;
                }
                usleep(20_000);
            }
            self::fail('Fixture HTTP server failed to start: ' . file_get_contents($Log));
        } finally {
            proc_terminate($Server);
            proc_close($Server);
        }
    }

    private function Get(string $Url, int $Status = 200, ?string $MediaType = null): string
    {
        $Stream = fopen($Url, 'rb', false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]));
        self::assertIsResource($Stream);
        try {
            $Headers = stream_get_meta_data($Stream)['wrapper_data'];
            self::assertMatchesRegularExpression('#^HTTP/\S+ ' . $Status . '\b#', $Headers[0], $Url);
            if ($MediaType !== null) {
                self::assertMatchesRegularExpression('/^Content-Type: ' . preg_quote($MediaType, '/') . '(?:;.*)?$/mi', implode("\n", $Headers));
            }
            return (string) stream_get_contents($Stream);
        } finally {
            fclose($Stream);
        }
    }
}
