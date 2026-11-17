<?php
declare(strict_types=1);

use Doctrine\DBAL\Configuration;
use GalacticShrine\Ender\DoctrineDbal\ConnectionFactory;
use GalacticShrine\Ender\DoctrineDbal\DocumentStore;
use GalacticShrine\Ender\DoctrineOrm\EntityManagerFactory;
use GalacticShrine\Ender\DoctrineMigrations\MigrationsFactory;
use GalacticShrine\Ender\Storage\JsonStore;
use GalacticShrine\Ender\Storage\YamlStore;
use GalacticShrine\Ender\StorageMigration\DocumentMigrator;
use GalacticShrine\Ender\StorageConfigBridge\VersionedConfigStore;
use GalacticShrine\Ender\OdysseyStorageBridge\VersionedPluginStateStore;
use GalacticShrine\Ender\DependencyInjection\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\withTmp;

final class DoctrineIntegrationTest extends TestCase
{
    public static function FileFormats(): iterable { yield ['json']; yield ['yaml']; }

    #[DataProvider('FileFormats')]
    public function testDbalCopiesToAndFromExistingFileStores(string $Format): void
    {
        if ($Format === 'yaml' && !extension_loaded('yaml')) { $this->markTestSkipped('ext-yaml missing'); }
        withTmp(function (string $Directory) use ($Format): void {
            $Files = $Format === 'json' ? new JsonStore($Directory) : new YamlStore($Directory);
            $Connection = ConnectionFactory::Create(['driver' => 'pdo_sqlite', 'memory' => true]);
            $Dbal = new DocumentStore($Connection); $Dbal->InitializeSchema();
            $Data = ['float' => 1.0, 'bool' => false, 'string' => '001', 'nested' => [[], null]];
            $Files->Save('settings', 0, $Data);
            $Migrator = new DocumentMigrator($Files, $Dbal);
            self::assertTrue($Migrator->Verify($Migrator->Copy('settings', 1)));
            $Dbal->Save('settings', 1, $Data + ['updated' => true]);
            $Return = new DocumentMigrator($Dbal, $Files);
            self::assertTrue($Return->Verify($Return->Copy('settings', 2, 1)));
            self::assertSame($Data + ['updated' => true], $Files->Load('settings')['data']);
        });
    }

    public function testDbalWorksWithConfigurationOdysseyAndEnderContainer(): void
    {
        $Container = new Container();
        $Container->Factory(\Doctrine\DBAL\Connection::class, fn () => ConnectionFactory::Create(['driver' => 'pdo_sqlite', 'memory' => true]));
        self::assertSame($Container->Get(\Doctrine\DBAL\Connection::class), $Container->Get(\Doctrine\DBAL\Connection::class));
        $Store = new DocumentStore($Container->Get(\Doctrine\DBAL\Connection::class)); $Store->InitializeSchema();
        $Config = new VersionedConfigStore($Store, 'settings');
        self::assertSame([], $Config->read());
        $Config->write(['locale' => 'fr']);
        self::assertSame(['locale' => 'fr'], (new VersionedConfigStore($Store, 'settings'))->read());
        $Plugins = new VersionedPluginStateStore($Store);
        self::assertSame(1, $Plugins->Save(0, []));
        self::assertSame(['revision' => 1, 'plugins' => []], $Plugins->Load());
    }

    public function testOrmDiffUsesExplicitSchemaScopeAndKeepsDocumentData(): void
    {
        withTmp(function (string $Directory): void {
            $Configuration = new Configuration();
            // Scope only the diff operation; keep migration metadata visible to execution.
            $Connection = ConnectionFactory::Create(['driver' => 'pdo_sqlite', 'memory' => true], $Configuration);
            $Store = new DocumentStore($Connection); $Store->InitializeSchema(); $Store->Save('keep', 0, ['preserved' => true]);
            $Entities = dirname(__DIR__, 2) . '/Php-Ender-DoctrineOrm/tests/Fixtures';
            require_once $Entities . '/Author.php'; require_once $Entities . '/Article.php';
            $Manager = EntityManagerFactory::Create($Connection, [$Entities]);
            $Factory = MigrationsFactory::FromEntityManager($Manager, ['GeneratedMigrations' => $Directory]);
            self::assertTrue($Factory->hasSchemaProvider());
            $Factory->getMetadataStorage()->ensureInitialized();
            $PreviousFilter = $Configuration->getSchemaAssetsFilter();
            try {
                $File = $Factory->getDiffGenerator()->generate('GeneratedMigrations\Version202611150001', '~^ender_test_~');
            } finally { $Configuration->setSchemaAssetsFilter($PreviousFilter); }
            $Reloaded = MigrationsFactory::FromEntityManager($Manager, ['GeneratedMigrations' => $Directory]);
            $Reloaded->getMetadataStorage()->ensureInitialized();
            self::assertSame(0, $Reloaded->getMetadataStorage()->getExecutedMigrations()->count());
            $Contents = file_get_contents($File);
            self::assertStringContainsString('CREATE TABLE ender_test_authors', $Contents);
            self::assertStringContainsString('CREATE TABLE ender_test_articles', $Contents);
            self::assertStringNotContainsString('ender_documents', $Contents);
            self::assertStringNotContainsString('ender_migration_versions', $Contents);
            self::assertSame(['preserved' => true], $Store->Load('keep')['data']);
            self::assertFalse($Connection->createSchemaManager()->tablesExist(['ender_test_authors']));
        });
    }
}
