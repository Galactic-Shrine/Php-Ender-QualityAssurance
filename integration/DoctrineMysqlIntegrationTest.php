<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Version;
use GalacticShrine\Ender\DoctrineDbal\ConnectionFactory;
use GalacticShrine\Ender\DoctrineDbal\DocumentStore;
use GalacticShrine\Ender\DoctrineOrm\EntityManagerFactory;
use GalacticShrine\Ender\DoctrineOrm\Tests\Fixtures\Author;
use GalacticShrine\Ender\DoctrineOrm\Tests\Fixtures\Article;
use GalacticShrine\Ender\DoctrineMigrations\MigrationsFactory;
use GalacticShrine\Ender\DoctrineMigrations\Tests\Fixtures\Version202611150002;
use GalacticShrine\Ender\Storage\MysqlStore;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/tests/Support/StorageContract.php';
require_once dirname(__DIR__, 2) . '/Php-Ender-DoctrineOrm/tests/Fixtures/Author.php';
require_once dirname(__DIR__, 2) . '/Php-Ender-DoctrineOrm/tests/Fixtures/Article.php';

/** Dedicated disposable schema only: exercises real DDL, ORM and legacy PDO compatibility. */
final class DoctrineMysqlIntegrationTest extends TestCase
{
    private function Connect(): Connection
    {
        $Host = getenv('ENDER_TEST_DOCTRINE_MYSQL_HOST');
        if (!extension_loaded('pdo_mysql') || !$Host) { $this->markTestSkipped('Set ENDER_TEST_DOCTRINE_MYSQL_HOST for a disposable MySQL schema.'); }
        return ConnectionFactory::Create([
            'driver' => 'pdo_mysql', 'host' => $Host, 'port' => (int) (getenv('ENDER_TEST_DOCTRINE_MYSQL_PORT') ?: 3306),
            'dbname' => getenv('ENDER_TEST_DOCTRINE_MYSQL_DATABASE') ?: 'ender_storage_test',
            'user' => getenv('ENDER_TEST_STORAGE_MYSQL_USER') ?: 'root',
            'password' => getenv('ENDER_TEST_STORAGE_MYSQL_PASSWORD') ?: '', 'charset' => 'utf8mb4',
        ]);
    }

    public function testDbalContractAndCompatibilityWithExistingPdoMysql(): void
    {
        $Connection = $this->Connect();
        $Store = new DocumentStore($Connection); $Store->InitializeSchema();
        $Key = 'doctrine-' . bin2hex(random_bytes(8));
        try {
            StorageContract::Verify($Store, new DocumentStore($this->Connect()), $Key);
            $Legacy = new MysqlStore($Connection->getNativeConnection());
            self::assertSame(['revision' => 3, 'data' => []], $Legacy->Load($Key));
            $Legacy->Save($Key, 3, ['via' => 'pdo']);
            self::assertSame(['via' => 'pdo'], $Store->Load($Key)['data']);
            $Store->Save($Key, 4, ['via' => 'dbal']);
            self::assertSame(['via' => 'dbal'], $Legacy->Load($Key)['data']);
            $Connection->beginTransaction();
            try {
                try { $Store->Save($Key, 5, []); self::fail('Transaction accepted'); }
                catch (LogicException) { self::assertTrue($Connection->isTransactionActive()); }
            } finally { $Connection->rollBack(); }
            $Native = $Connection->getNativeConnection();
            $Native->setAttribute(PDO::ATTR_AUTOCOMMIT, false);
            try {
                try { $Store->Load($Key); self::fail('Native autocommit disabled accepted'); }
                catch (LogicException) { self::assertFalse((bool) $Native->getAttribute(PDO::ATTR_AUTOCOMMIT)); }
            } finally { $Native->setAttribute(PDO::ATTR_AUTOCOMMIT, true); }
        } finally {
            $Connection->executeStatement('DELETE FROM ender_documents WHERE document_key IN (?, ?, ?, ?)', [$Key, $Key . '-Case', $Key . '-case', $Key . '-missing']);
            $Connection->close();
        }
    }

    public function testOrmPersistsAndReloadsRelationsOnMysql(): void
    {
        $Connection = $this->Connect();
        self::assertFalse($Connection->createSchemaManager()->tablesExist(['ender_test_authors']));
        self::assertFalse($Connection->createSchemaManager()->tablesExist(['ender_test_articles']));
        $Manager = EntityManagerFactory::Create($Connection, [dirname(__DIR__, 2) . '/Php-Ender-DoctrineOrm/tests/Fixtures']);
        try {
            (new SchemaTool($Manager))->createSchema($Manager->getMetadataFactory()->getAllMetadata());
            $Article = new Article('MySQL 🌌', new Author('Luna'));
            $Manager->persist($Article); $Manager->flush(); $Id = $Article->Id; $Manager->clear();
            $Loaded = $Manager->find(Article::class, $Id);
            self::assertSame('MySQL 🌌', $Loaded->Title);
            self::assertSame('Luna', $Loaded->Author->Name);
            $Loaded->Title = 'updated'; $Manager->flush(); $Manager->clear();
            self::assertSame('updated', $Manager->find(Article::class, $Id)->Title);
        } finally {
            $Manager->clear();
            $Connection->executeStatement('DROP TABLE IF EXISTS ender_test_articles');
            $Connection->executeStatement('DROP TABLE IF EXISTS ender_test_authors');
            $Connection->close();
        }
    }

    public function testRealMysqlSchemaMigrationAndRollback(): void
    {
        $Connection = $this->Connect();
        self::assertFalse($Connection->createSchemaManager()->tablesExist(['ender_test_migration_items']));
        self::assertFalse($Connection->createSchemaManager()->tablesExist(['ender_doctrine_mysql_versions']));
        $Paths = ['GalacticShrine\Ender\DoctrineMigrations\Tests\Fixtures' => dirname(__DIR__, 2) . '/Php-Ender-DoctrineMigrations/tests/Fixtures'];
        try {
            $Factory = MigrationsFactory::FromConnection($Connection, $Paths, 'ender_doctrine_mysql_versions');
            $Factory->getMetadataStorage()->ensureInitialized();
            $Plan = $Factory->getMigrationPlanCalculator()->getPlanUntilVersion(new Version(Version202611150002::class));
            foreach ($Plan->getItems() as $Item) { self::assertFalse($Item->getMigration()->isTransactional()); }
            $Factory->getMigrator()->migrate($Plan, new MigratorConfiguration());
            self::assertSame('preserved', $Connection->fetchOne('SELECT label FROM ender_test_migration_items WHERE id = 1'));
            self::assertSame(2, $Factory->getMetadataStorage()->getExecutedMigrations()->count());
            self::assertFalse($Connection->isTransactionActive());
            $Factory = MigrationsFactory::FromConnection($Connection, $Paths, 'ender_doctrine_mysql_versions');
            $Factory->getMigrator()->migrate($Factory->getMigrationPlanCalculator()->getPlanUntilVersion(new Version('0')), new MigratorConfiguration());
            self::assertFalse($Connection->createSchemaManager()->tablesExist(['ender_test_migration_items']));
            self::assertSame(0, $Factory->getMetadataStorage()->getExecutedMigrations()->count());
        } finally {
            $Connection->executeStatement('DROP TABLE IF EXISTS ender_test_migration_items');
            $Connection->executeStatement('DROP TABLE IF EXISTS ender_doctrine_mysql_versions');
            $Connection->close();
        }
    }
}
