<?php
declare(strict_types=1);

use GalacticShrine\Ender\Storage\MysqlStore;
use GalacticShrine\Ender\OdysseyStorageBridge\VersionedPluginStateStore;
use GalacticShrine\Odyssey\Admin\PluginAdministration;
use GalacticShrine\Odyssey\Plugin\PluginManager;
use GalacticShrine\Odyssey\Plugin\PluginManifest;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/tests/Support/StorageContract.php';

/** Use a dedicated disposable schema: this suite provisions ender_documents. */
final class MysqlStorageIntegrationTest extends TestCase
{
    private function Connect(): PDO
    {
        $Dsn = getenv('ENDER_TEST_STORAGE_MYSQL_DSN');
        if (!extension_loaded('pdo_mysql') || !is_string($Dsn) || $Dsn === '') {
            $this->markTestSkipped('Set ENDER_TEST_STORAGE_MYSQL_DSN for a dedicated MySQL test schema and enable pdo_mysql.');
        }
        return new PDO($Dsn, getenv('ENDER_TEST_STORAGE_MYSQL_USER') ?: 'root',
            getenv('ENDER_TEST_STORAGE_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    public function testRealMysqlContractAndReopening(): void
    {
        $Database = $this->Connect();
        $A = new MysqlStore($Database);
        $B = new MysqlStore($this->Connect());
        $A->InitializeSchema();
        $Key = 'test-' . bin2hex(random_bytes(8));
        try {
            StorageContract::Verify($A, $B, $Key);
            $Fresh = new MysqlStore($this->Connect());
            self::assertSame(['revision' => 3, 'data' => []], $Fresh->Load($Key));
        } finally { $this->Cleanup($Database, $Key); }
    }

    public function testMysqlTransactionsAndOdysseyPluginState(): void
    {
        $Database = $this->Connect();
        $Backend = new MysqlStore($Database);
        $Backend->InitializeSchema();
        $Key = 'test-' . bin2hex(random_bytes(8));
        try {
            $Database->beginTransaction();
            try {
                try { $Backend->Save($Key, 0, []); self::fail('Expected transaction rejection.'); }
                catch (LogicException) { self::assertTrue($Database->inTransaction()); }
            } finally { $Database->rollBack(); }
            $Database->setAttribute(PDO::ATTR_AUTOCOMMIT, false);
            try {
                try { $Backend->Load($Key); self::fail('Expected disabled autocommit rejection.'); }
                catch (LogicException) { self::assertTrue(true); }
            } finally { $Database->setAttribute(PDO::ATTR_AUTOCOMMIT, true); }
            $Plugins = new PluginManager();
            $Plugins->RegisterManifest(new PluginManifest('theme', '1.0.0'));
            $Admin = new PluginAdministration($Plugins, new VersionedPluginStateStore($Backend, $Key));
            self::assertSame(1, $Admin->Apply('theme', 'enable', 0));
            $Fresh = new PluginManager();
            $Fresh->RegisterManifest(new PluginManifest('theme', '1.0.0'));
            (new PluginAdministration($Fresh, new VersionedPluginStateStore(new MysqlStore($this->Connect()), $Key)))->Refresh();
            self::assertTrue($Fresh->IsEnabled('theme'));
        } finally { $this->Cleanup($Database, $Key); }
    }


    public static function MigrationBackends(): iterable
    {
        foreach (['json', 'yaml', 'sqlite'] as $Format) { yield $Format => [$Format]; }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('MigrationBackends')]
    public function testMigrationToAndFromRealMysql(string $Format): void
    {
        if ($Format === 'yaml' && !extension_loaded('yaml')) { $this->markTestSkipped('ext-yaml missing'); }
        $Database = $this->Connect();
        $Mysql = new MysqlStore($Database);
        $Mysql->InitializeSchema();
        $Key = 'test-migration-' . bin2hex(random_bytes(8));
        $Directory = sys_get_temp_dir() . '/ender-mysql-migration-' . bin2hex(random_bytes(8));
        mkdir($Directory, 0700);
        try {
            $Local = match ($Format) {
                'json' => new \GalacticShrine\Ender\Storage\JsonStore($Directory),
                'yaml' => new \GalacticShrine\Ender\Storage\YamlStore($Directory),
                'sqlite' => new \GalacticShrine\Ender\Storage\SqliteStore(new PDO('sqlite::memory:')),
            };
            if ($Local instanceof \GalacticShrine\Ender\Storage\SqliteStore) { $Local->InitializeSchema(); }
            $Data = ['text' => 'Étoiles 🌌', 'whole_float' => 1.0, 'numeric_string' => '001', 'empty' => [], 'null' => null];
            $Local->Save($Key, 0, $Data);
            $ToMysql = new \GalacticShrine\Ender\StorageMigration\DocumentMigrator($Local, $Mysql);
            self::assertSame(0, $ToMysql->Preview($Key)->TargetRevision);
            $Receipt = $ToMysql->Copy($Key, 1);
            self::assertTrue($ToMysql->Verify($Receipt));
            self::assertSame(['revision' => 1, 'data' => $Data], $Mysql->Load($Key));
            try { $ToMysql->Copy($Key, 1); self::fail('Existing MySQL document overwritten'); }
            catch (\GalacticShrine\Ender\Storage\Exception\StorageConflictException) { self::assertSame($Data, $Mysql->Load($Key)['data']); }
            $Data['updated'] = true;
            $Mysql->Save($Key, 1, $Data);
            $FromMysql = new \GalacticShrine\Ender\StorageMigration\DocumentMigrator($Mysql, $Local);
            $Return = $FromMysql->Copy($Key, 2, 1);
            self::assertTrue($FromMysql->Verify($Return));
            self::assertSame(['revision' => 2, 'data' => $Data], $Local->Load($Key));
            self::assertSame(['revision' => 2, 'data' => $Data], $Mysql->Load($Key));
        } finally {
            $this->Cleanup($Database, $Key);
            foreach (glob($Directory . '/*') ?: [] as $File) { unlink($File); }
            rmdir($Directory);
        }
    }

    private function Cleanup(PDO $Database, string $Key): void
    {
        $Statement = $Database->prepare('DELETE FROM ender_documents WHERE document_key IN (?, ?, ?, ?)');
        $Statement->execute([$Key, $Key . '-Case', $Key . '-case', $Key . '-missing']);
    }
}