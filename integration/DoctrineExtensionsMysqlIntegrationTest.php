<?php
declare(strict_types=1);

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\TypeRegistry;
use Doctrine\ORM\Tools\SchemaTool;
use GalacticShrine\Ender\Console\Application;
use GalacticShrine\Ender\Console\Output\BufferedOutput;
use GalacticShrine\Ender\DoctrineConsole\MigrationsCommands;
use GalacticShrine\Ender\DoctrineDbal\ConnectionFactory;
use GalacticShrine\Ender\DoctrineGsId\GsIdType;
use GalacticShrine\Ender\DoctrineGsId\GsIdTypes;
use GalacticShrine\Ender\DoctrineGsId\Tests\Fixtures\Record;
use GalacticShrine\Ender\DoctrineGsId\Tests\Fixtures\BinaryRecord;
use GalacticShrine\Ender\DoctrineMigrations\MigrationsFactory;
use GalacticShrine\Ender\DoctrineOrm\EntityManagerFactory;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

require_once dirname(__DIR__, 2) . '/Php-Ender-DoctrineGsId/tests/Fixtures/Record.php';
require_once dirname(__DIR__, 2) . '/Php-Ender-DoctrineGsId/tests/Fixtures/BinaryRecord.php';

/** Run only against a disposable schema, alongside the alpha.13 integration tests. */
final class DoctrineExtensionsMysqlIntegrationTest extends TestCase
{
    private function Connect(): Connection
    {
        $Host = getenv('ENDER_TEST_DOCTRINE_MYSQL_HOST');
        if (!extension_loaded('pdo_mysql') || !$Host) { $this->markTestSkipped('A disposable MySQL schema is required.'); }
        $Registry = new TypeRegistry();
        GsIdTypes::Register($Registry);
        return ConnectionFactory::Create([
            'driver' => 'pdo_mysql', 'host' => $Host, 'port' => (int) (getenv('ENDER_TEST_DOCTRINE_MYSQL_PORT') ?: 3306),
            'dbname' => getenv('ENDER_TEST_DOCTRINE_MYSQL_DATABASE') ?: 'ender_storage_test',
            'user' => getenv('ENDER_TEST_STORAGE_MYSQL_USER') ?: 'root',
            'password' => getenv('ENDER_TEST_STORAGE_MYSQL_PASSWORD') ?: '', 'charset' => 'utf8mb4',
        ], (new Configuration())->setTypeProvider($Registry));
    }

    public static function Mappings(): iterable
    {
        yield 'legacy hexadecimal' => [Record::class, 'ender_gsid_records', GsIdType::NAME, 'char(64)'];
        yield 'default binary' => [BinaryRecord::class, 'ender_gsid_binary_records', GsIdTypes::DEFAULT, 'binary(32)'];
    }

    #[DataProvider('Mappings')]
    public function testGsIdPrimaryAndForeignKeysPersistWithoutSchemaChurn(string $Class, string $Table, string $Type, string $SqlType): void
    {
        $Connection = $this->Connect();
        self::assertFalse($Connection->createSchemaManager()->tablesExist([$Table]));
        $Manager = EntityManagerFactory::Create($Connection, [dirname(__DIR__, 2) . '/Php-Ender-DoctrineGsId/tests/Fixtures']);
        try {
            $Schema = new SchemaTool($Manager);
            $Metadata = [$Manager->getClassMetadata($Class)];
            $Schema->createSchema($Metadata);
            foreach (['id', 'parent_id'] as $Column) {
                self::assertSame($SqlType, $Connection->fetchOne(
                    'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                    [$Table, $Column],
                ));
            }
            $Parent = new $Class('Parent 🌌'); $Child = new $Class('Enfant'); $Child->Parent = $Parent;
            $Child->Id = new \GalacticShrine\Ender\Bridge\GsId\GsIdIdentifier(
                \GalacticShrine\GsId\GsId::fromBytes(str_repeat("\0\xFF\x80\x20", 8)),
            );
            $Manager->persist($Parent); $Manager->persist($Child); $Manager->flush();
            $Id = $Child->Id; $Manager->clear();
            $Loaded = $Manager->find($Class, $Id);
            self::assertSame($Id->ToStorageString(), $Loaded->Id->ToStorageString());
            self::assertSame('Parent 🌌', $Loaded->Parent->Label);
            self::assertSame($Type === GsIdTypes::DEFAULT ? $Id->ToGsId()->toBytes() : $Id->ToStorageString(), $Connection->fetchOne(
                'SELECT id FROM ' . $Table . ' WHERE id = ?', [$Id], [$Type]));
            // Compare this fixture's schema only; stored configuration may share the test database.
            $Configuration = $Connection->getConfiguration();
            $PreviousFilter = $Configuration->getSchemaAssetsFilter();
            $Configuration->setSchemaAssetsFilter(static fn (string $Name): bool => $Name === $Table);
            try { self::assertSame([], $Schema->getUpdateSchemaSql($Metadata)); }
            finally { $Configuration->setSchemaAssetsFilter($PreviousFilter); }
            $Loaded->Label = 'Modifié'; $Manager->flush(); $Manager->clear();
            self::assertSame('Modifié', $Manager->find($Class, $Id)->Label);
            $Manager->remove($Manager->find($Class, $Id)); $Manager->flush();
            self::assertNull($Manager->find($Class, $Id));
        } finally {
            $Manager->clear();
            $Connection->executeStatement('DROP TABLE IF EXISTS ' . $Table);
            $Connection->close();
        }
    }

    public function testNativeConsolePlansAppliesAndRevertsOnMysql(): void
    {
        $Connection = $this->Connect();
        self::assertFalse($Connection->createSchemaManager()->tablesExist(['ender_console_items']));
        self::assertFalse($Connection->createSchemaManager()->tablesExist(['ender_console_mysql_versions']));
        $Application = new Application();
        MigrationsCommands::Register($Application, fn () => MigrationsFactory::FromConnection($Connection,
            ['GalacticShrine\Ender\DoctrineConsole\Tests\Fixtures' => dirname(__DIR__, 2) . '/Php-Ender-DoctrineConsole/tests/Fixtures'],
            'ender_console_mysql_versions'));
        try {
            self::assertSame(0, $Application->Run(['migrations:status'], new BufferedOutput()));
            self::assertSame(0, $Application->Run(['migrations:plan'], new BufferedOutput()));
            self::assertFalse($Connection->createSchemaManager()->tablesExist(['ender_console_mysql_versions']));
            $Connection->getNativeConnection()->setAttribute(PDO::ATTR_AUTOCOMMIT, false);
            try {
                self::assertSame(1, $Application->Run(['migrations:migrate', '--execute'], new BufferedOutput()));
                self::assertFalse((bool) $Connection->getNativeConnection()->getAttribute(PDO::ATTR_AUTOCOMMIT));
            } finally { $Connection->getNativeConnection()->setAttribute(PDO::ATTR_AUTOCOMMIT, true); }
            self::assertSame(0, $Application->Run(['migrations:migrate', '--execute'], new BufferedOutput()));
            self::assertSame('Luna', $Connection->fetchOne('SELECT label FROM ender_console_items WHERE id = 1'));
            self::assertSame(0, $Application->Run(['migrations:migrate', '--execute'], new BufferedOutput()));
            self::assertSame(0, $Application->Run(['migrations:migrate', '--target=0', '--execute'], new BufferedOutput()));
            self::assertFalse($Connection->createSchemaManager()->tablesExist(['ender_console_items']));
            self::assertSame(0, (int) $Connection->fetchOne('SELECT COUNT(*) FROM ender_console_mysql_versions'));
        } finally {
            $Connection->executeStatement('DROP TABLE IF EXISTS ender_console_items');
            $Connection->executeStatement('DROP TABLE IF EXISTS ender_console_mysql_versions');
            $Connection->close();
        }
    }
}
