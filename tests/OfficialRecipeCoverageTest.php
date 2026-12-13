<?php
declare(strict_types=1);

use GalacticShrine\Ender\Application\{Bootstrap, Configuration, ServiceLoader};
use GalacticShrine\Ender\Bridge\HttpSecurity\{CsrfMiddleware, SecurityHeadersMiddleware};
use GalacticShrine\Ender\Bridge\HttpSession\SessionMiddleware;
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\DevTool\DevToolModule;
use GalacticShrine\Ender\DevToolDoctrine\DoctrineModule;
use GalacticShrine\Ender\HttpFoundation\{Request, Response};
use GalacticShrine\Ender\HttpKernel\RequestHandlerInterface;
use GalacticShrine\Ender\Recipes\{RecipeManager, RecipeRepository};
use GalacticShrine\Ender\RecipesOfficial\CatalogReview;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OfficialRecipeCoverageTest extends TestCase
{
    private const NEW_RECIPES = ['ender/session', 'ender/http-session', 'ender/security-csrf', 'ender/http-security',
        'ender/rate-limiter', 'ender/doctrine-console'];
    private string $Root;

    protected function setUp(): void
    {
        $this->Root = sys_get_temp_dir() . '/ender-official-catalog-' . bin2hex(random_bytes(8));
        mkdir($this->Root, 0700);
    }

    protected function tearDown(): void
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->Root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST) as $File) {
            $File->isDir() ? rmdir($File->getPathname()) : unlink($File->getPathname());
        }
        rmdir($this->Root);
    }

    public function testOfficialCoverageAcceptsCompatiblePatchesAndRequiresAnIndexedSeries(): void
    {
        $Workspace = dirname(__DIR__, 2);
        $Catalog = $Workspace . '/Php-Ender-RecipesOfficial';
        require_once $Catalog . '/tools/CatalogReview.php';
        $Review = new CatalogReview($Workspace, $Catalog);
        $Coverage = $Review->Verify();
        self::assertGreaterThanOrEqual(59, $Coverage['packages']);
        self::assertGreaterThanOrEqual(8, $Coverage['recipes']);
        self::assertGreaterThanOrEqual(4, $Coverage['pinned_history']);
        self::assertSame($Coverage, $Review->Verify('ender/session', '0.1.1'));
        self::assertSame($Coverage, $Review->Verify('galactic-shrine/translation-contracts', '0.1.1'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing official recipe for package series ender/session@0.2');
        $Review->Verify('ender/session', '0.2.0');
    }

    public function testReleaseGateAndResolverUseSeriesWithoutDiscardingExplicitConstraintsOrPins(): void
    {
        require_once dirname(__DIR__, 2) . '/Php-Ender-RecipesOfficial/tools/CatalogReview.php';
        require_once __DIR__ . '/Support/SeriesCatalog.php';
        $Catalog = $this->Root . '/catalog';
        $Package = SeriesCatalog::PACKAGE;
        $Dependency = SeriesCatalog::DEPENDENCY;
        $History = SeriesCatalog::Write($Catalog, false);
        $Projects = [];
        $Packages = [];
        foreach ([$Package => ['feature', '1.2.3', 'recipe'], $Dependency => ['dependency', '3.1.3', 'none']] as $Name => [$Id, $Version, $Status]) {
            $Directory = 'Php-Ender-Fixture-' . $Id;
            mkdir($this->Root . '/' . $Directory);
            $Manifest = ['name' => $Name, 'type' => 'library'];
            file_put_contents($this->Root . '/' . $Directory . '/composer.json', json_encode($Manifest, JSON_THROW_ON_ERROR));
            $Projects[] = ['name' => $Name, 'kind' => 'package', 'directory' => $Directory];
            $Packages[$Name] = ['reviewed_version' => $Version, 'manifest_sha256' => CatalogReview::ManifestHash($Manifest),
                'status' => $Status, 'reason' => 'Isolated version selection fixture.'];
        }
        mkdir($this->Root . '/Php-Ender-Workspace');
        file_put_contents($this->Root . '/Php-Ender-Workspace/projects.json', json_encode(['projects' => $Projects], JSON_THROW_ON_ERROR));
        $WriteCoverage = static function (array $History) use ($Catalog, $Packages): void {
            file_put_contents($Catalog . '/coverage.json', json_encode(['schema' => 1, 'packages' => $Packages,
                'pinned_history' => $History], JSON_THROW_ON_ERROR));
        };
        $WriteCoverage($History);
        $Review = new CatalogReview($this->Root, $Catalog);
        $Before = $Review->Verify($Package, '1.2.3');
        self::assertSame($Before, $Review->Verify($Package, '1.2.4'));
        foreach ([$Package => '1.3.0', $Dependency => '3.1.2'] as $Name => $Version) {
            try {
                $Review->Verify($Name, $Version);
                self::fail('An unindexed series or incompatible dependency was accepted.');
            } catch (RuntimeException $Error) {
                self::assertStringContainsString($Name === $Package ? 'Missing official recipe' : 'violates an official recipe constraint',
                    $Error->getMessage());
            }
        }

        $BeforeHash = $History[$Package . '/0.1.0']['sha256'];
        SeriesCatalog::Write($Catalog);
        self::assertSame(3, $Review->Verify($Package, '1.3.0')['manifests']);
        self::assertSame(3, $Review->Verify($Package, '2.0.0')['manifests']);
        $Repository = new RecipeRepository($Catalog, true);
        $Versions = [$Package => '1.2.3.0', $Dependency => '3.1.3'];
        self::assertSame($BeforeHash, $Repository->Load($Package, null, $Versions)['checksum']);
        $Versions[$Package] = '1.2.4.0';
        self::assertSame($BeforeHash, $Repository->Load($Package, null, $Versions)['checksum']);
        $Versions[$Package] = '1.3.0';
        self::assertSame('0.2.0', $Repository->Load($Package, null, $Versions)['manifest']['version']);
        self::assertSame($BeforeHash, $Repository->Load($Package, '0.1.0', $Versions)['checksum']);
        $Versions[$Package] = '1.4.0';
        self::assertNull($Repository->Resolve($Package, null, $Versions));
        $Versions[$Package] = 'dev-main';
        self::assertNull($Repository->Resolve($Package, null, $Versions));

        $ComposerPath = $this->Root . '/Php-Ender-Fixture-feature/composer.json';
        $ComposerSource = file_get_contents($ComposerPath);
        $ComposerManifest = json_decode($ComposerSource, true, flags: JSON_THROW_ON_ERROR);
        $ComposerManifest['description'] = 'Changed package manifest';
        file_put_contents($ComposerPath, json_encode($ComposerManifest, JSON_THROW_ON_ERROR));
        try {
            $Review->Verify($Package, '1.2.4');
            self::fail('A patch in the same series bypassed manifest review.');
        } catch (RuntimeException $Error) {
            self::assertStringContainsString('Composer manifest changed', $Error->getMessage());
        } finally {
            file_put_contents($ComposerPath, $ComposerSource);
        }

        $IndexPath = $Catalog . '/catalog.json';
        $Index = json_decode(file_get_contents($IndexPath), true, flags: JSON_THROW_ON_ERROR);
        unset($Index['series'][$Package]['1.2']);
        file_put_contents($IndexPath, json_encode($Index, JSON_THROW_ON_ERROR));
        try {
            $Review->Verify($Package, '1.3.0');
            self::fail('The release removed the lookup entry for a historical series.');
        } catch (RuntimeException $Error) {
            self::assertStringContainsString('Missing historical recipe series', $Error->getMessage());
        }

        unset($Index['series']);
        file_put_contents($IndexPath, json_encode($Index, JSON_THROW_ON_ERROR));
        $Legacy = new RecipeRepository($Catalog, true);
        $Versions[$Package] = '1.2.4';
        self::assertSame($BeforeHash, $Legacy->Load($Package, '0.1.0', $Versions)['checksum']);
    }

    public function testOfficialCoverageAlsoRequiresAPackageWithNoApplicableRecipe(): void
    {
        $Workspace = dirname(__DIR__, 2);
        require_once $Workspace . '/Php-Ender-RecipesOfficial/tools/CatalogReview.php';
        $Coverage = json_decode(file_get_contents($Workspace . '/Php-Ender-RecipesOfficial/coverage.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($Coverage['packages']['ender/dependency-injection']);
        file_put_contents($this->Root . '/coverage.json', json_encode($Coverage, JSON_THROW_ON_ERROR));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('complete package inventory');
        (new CatalogReview($Workspace, $this->Root))->Verify();
    }

    public static function Backends(): array
    {
        return [['json'], ['yaml'], ['sqlite'], ['mysql']];
    }

    #[DataProvider('Backends')]
    public function testDevToolRecipesUseTheStoredModuleMapAndPreserveExplicitActivation(string $Backend): void
    {
        $Bootstrap = $this->Bootstrap($Backend);
        $Storage = $Bootstrap->Open(true);
        $Repository = new RecipeRepository(dirname(__DIR__, 2) . '/Php-Ender-RecipesOfficial', true);
        $Manager = new RecipeManager($this->Root, $Storage->Store, $Bootstrap->Key);
        $Document = ['schema' => 1, 'parameters' => [], 'modules' => [], 'services' => [], 'commands' => [], 'routes' => []];
        $Versions = array_fill_keys(['ender/devtool', 'ender/devtool-doctrine', 'ender/application', 'ender/doctrine-dbal'], '0.1.0');
        $Kernel = "<?php\n// Existing project bootstrap\n";
        mkdir($this->Root . '/src');
        file_put_contents($this->Root . '/src/Kernel.php', $Kernel);

        try {
            $Storage->Initialize();
            $Revision = $Storage->Store->Save($Bootstrap->Key, 0, $Document);
            foreach (['ender/devtool' => DevToolModule::class, 'ender/devtool-doctrine' => DoctrineModule::class] as $Name => $Class) {
                $Recipe = $Repository->Load($Name, '0.2.0', $Versions);
                $Revision = $Manager->Apply($Recipe, $Revision);
                self::assertSame($Revision, $Manager->Apply($Recipe, $Revision));
                self::assertSame([$Class => ['dev' => true]], $Storage->Store->Load($Bootstrap->Key)['data']['modules']);
                $Revision = $Manager->Remove($Name, $Revision);
                self::assertSame([], $Storage->Store->Load($Bootstrap->Key)['data']['modules']);

                $Customized = $Document;
                $Customized['modules'][$Class] = ['all' => false];
                $Revision = $Storage->Store->Save($Bootstrap->Key, $Revision, $Customized);
                try {
                    $Manager->Apply($Recipe, $Revision);
                    self::fail('A recipe changed the project module activation.');
                } catch (RuntimeException $Error) {
                    self::assertStringContainsString('conflicts with existing configuration', $Error->getMessage());
                }
                $Snapshot = $Storage->Store->Load($Bootstrap->Key);
                self::assertSame($Revision, $Snapshot['revision']);
                self::assertSame($Customized, $Snapshot['data']);
                $Revision = $Storage->Store->Save($Bootstrap->Key, $Revision, $Document);
                self::assertSame($Kernel, file_get_contents($this->Root . '/src/Kernel.php'));
            }
        } finally { $Storage->Close(); }
    }

    #[DataProvider('Backends')]
    public function testNewOfficialRecipesInstallUpdateAndRemoveWithoutOverwritingProjectSettings(string $Backend): void
    {
        $Bootstrap = $this->Bootstrap($Backend);
        $Storage = $Bootstrap->Open(true);
        $Repository = new RecipeRepository(dirname(__DIR__, 2) . '/Php-Ender-RecipesOfficial', true);
        $Manager = new RecipeManager($this->Root, $Storage->Store, $Bootstrap->Key);
        $Existing = ['class' => stdClass::class, 'arguments' => []];
        $Document = ['schema' => 1, 'parameters' => ['framework' => ['locale' => 'fr']],
            'modules' => [], 'services' => ['project.existing' => $Existing], 'commands' => [], 'routes' => []];
        $Versions = array_fill_keys([...self::NEW_RECIPES, 'ender/application', 'ender/doctrine-migrations'], '0.1.0');
        try {
            $Storage->Initialize();
            $Revision = $Storage->Store->Save($Bootstrap->Key, 0, $Document);
            foreach (self::NEW_RECIPES as $Name) {
                $Recipe = $Repository->Load($Name, '0.1.0', $Versions);
                self::assertSame($Revision, $Manager->Preview($Recipe)['expected_revision']);
                $Revision = $Manager->Apply($Recipe, $Revision);
                self::assertSame($Revision, $Manager->Apply($Recipe, $Revision));
            }
            self::assertEqualsCanonicalizing(self::NEW_RECIPES, array_keys($Manager->Installed()));
            $Data = $Storage->Store->Load($Bootstrap->Key)['data'];
            self::assertSame($Existing, $Data['services']['project.existing']);
            self::assertSame([], $Data['commands']);
            self::assertArrayNotHasKey('middlewares', $Data['parameters']['framework']);
            $this->ExerciseServices($Data);

            $Upgrade = $Repository->Load('ender/http-security', '0.1.0', $Versions);
            $Upgrade['manifest']['version'] = '0.2.0';
            $Upgrade['manifest']['configuration'][0]['value']['arguments'] = ["default-src 'self'"];
            $Upgrade['checksum'] = hash('sha256', json_encode($Upgrade['manifest'], JSON_THROW_ON_ERROR) . '[]');
            self::assertSame($Revision, $Manager->PreviewUpdate($Upgrade)['expected_revision']);
            $Revision = $Manager->Update($Upgrade, $Revision);
            self::assertSame('0.2.0', $Manager->Installed()['ender/http-security']['version']);
            $Data = $Storage->Store->Load($Bootstrap->Key)['data'];
            $Services = $this->Services($Data);
            self::assertSame("default-src 'self'", $Services->Get('ender.http_security.headers')->Apply(new Response())->Header('content-security-policy'));

            $Edited = $Data;
            $Edited['services']['ender.http_security.headers']['arguments'] = ["default-src 'none'"];
            $Revision = $Storage->Store->Save($Bootstrap->Key, $Revision, $Edited);
            try {
                $Manager->Remove('ender/http-security', $Revision);
                self::fail('Removal accepted a customized recipe service.');
            } catch (RuntimeException $Error) {
                self::assertStringContainsString('edited', $Error->getMessage());
            }
            self::assertSame(["default-src 'none'"], $Storage->Store->Load($Bootstrap->Key)['data']['services']['ender.http_security.headers']['arguments']);
            $Revision = $Storage->Store->Save($Bootstrap->Key, $Revision, $Data);
            foreach (array_reverse(self::NEW_RECIPES) as $Name) { $Revision = $Manager->Remove($Name, $Revision); }
            $Restored = $Storage->Store->Load($Bootstrap->Key)['data'];
            self::assertSame(['project.existing' => $Existing], $Restored['services']);
            self::assertSame('fr', $Restored['parameters']['framework']['locale']);
            self::assertSame([], $Manager->Installed());
            self::assertDirectoryExists($this->Root . '/var/storage/sessions');
            if ($Backend === 'sqlite') {
                $Database = new PDO('sqlite:' . $this->Root . '/config.sqlite');
                self::assertSame(0, (int) $Database->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'ender_documents'")->fetchColumn());
            }
        } finally { $Storage->Close(); }
    }

    private function Services(array $Data): Container
    {
        $Services = new Container();
        ServiceLoader::Load($Data['services'], $Services, new Configuration($Data['parameters'], $this->Root, 'test'));
        return $Services;
    }

    private function ExerciseServices(array $Data): void
    {
        $Services = $this->Services($Data);
        $Headers = $Services->Get('ender.http_security.headers');
        self::assertInstanceOf(SecurityHeadersMiddleware::class, $Headers);
        $Response = $Headers->Apply(new Response());
        self::assertSame('nosniff', $Response->Header('x-content-type-options'));
        self::assertNull($Response->Header('strict-transport-security'));
        self::assertInstanceOf(CsrfMiddleware::class, $Services->Get('ender.http_security.csrf'));
        $Middleware = $Services->Get('ender.http_session.file');
        self::assertInstanceOf(SessionMiddleware::class, $Middleware);
        $Response = $Middleware->Process(new Request('GET', '/'), new class implements RequestHandlerInterface {
            public function Handle(Request $Request): Response { return new Response(); }
        });
        self::assertCount(1, $Response->Cookies);
        self::assertStringContainsString('__Host-ender_session=', $Response->Cookies[0]->ToHeaderValue());
        self::assertStringContainsString('Secure', $Response->Cookies[0]->ToHeaderValue());
        $Limiter = $Services->Get('ender.rate_limiter.local');
        self::assertTrue($Limiter->Attempt('fixture', 1, 60)->Allowed);
        self::assertFalse($Limiter->Attempt('fixture', 1, 60)->Allowed);
        self::assertSame('migrations:status', $Services->Get('ender.doctrine_console.status')->GetName());
        self::assertSame('migrations:plan', $Services->Get('ender.doctrine_console.plan')->GetName());
        self::assertSame('migrations:migrate', $Services->Get('ender.doctrine_console.migrate')->GetName());
    }

    private function Bootstrap(string $Backend): Bootstrap
    {
        if ($Backend === 'yaml' && !extension_loaded('yaml')) { self::markTestSkipped('Optional YAML extension missing.'); }
        $Path = $Backend === 'sqlite' ? $this->Root . '/config.sqlite' : $this->Root . '/configuration';
        $Connection = $Backend === 'sqlite' ? ['driver' => 'pdo_sqlite', 'path' => $Path] : [];
        if ($Backend === 'mysql') {
            $Database = getenv('ENDER_TEST_CONFIG_MYSQL_DATABASE');
            if ($Database === false || $Database === '') { self::markTestSkipped('Dedicated MySQL test schema not configured.'); }
            self::assertMatchesRegularExpression('/\Aender_test_[a-zA-Z0-9_]+\z/D', $Database);
            $Connection = ['driver' => 'pdo_mysql', 'host' => getenv('ENDER_TEST_CONFIG_MYSQL_HOST'),
                'port' => (int) getenv('ENDER_TEST_CONFIG_MYSQL_PORT'), 'dbname' => $Database,
                'user' => getenv('ENDER_TEST_CONFIG_MYSQL_USER'), 'password' => getenv('ENDER_TEST_CONFIG_MYSQL_PASSWORD')];
        }
        return new Bootstrap($this->Root, 'test', $Backend, 'catalog.' . bin2hex(random_bytes(8)), $Path, $Connection, Layout: 'tables');
    }
}
