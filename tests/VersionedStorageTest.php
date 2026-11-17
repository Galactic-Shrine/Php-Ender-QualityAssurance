<?php
declare(strict_types=1);

use GalacticShrine\Ender\Storage\DocumentCodec;
use GalacticShrine\Ender\Storage\JsonStore;
use GalacticShrine\Ender\Storage\MysqlStore;
use GalacticShrine\Ender\Storage\SqliteStore;
use GalacticShrine\Ender\Storage\YamlStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\withTmp;

require_once __DIR__ . '/Support/StorageContract.php';

final class VersionedStorageTest extends TestCase
{
    public static function Backends(): array { return [['json'], ['yaml'], ['sqlite']]; }

    #[DataProvider('Backends')]
    public function testInterchangeableBackendContract(string $Backend): void
    {
        $this->WithStores($Backend, static fn ($A, $B) => StorageContract::Verify($A, $B, 'contract'));
    }

    #[DataProvider('Backends')]
    public function testInvalidWritesLeaveDataAndRevisionUnchanged(string $Backend): void
    {
        $this->WithStores($Backend, static function ($A, $B): void {
            $A->Save('valid', 0, ['original' => true]);
            $Deep = [];
            for ($Index = 0; $Index < 40; ++$Index) { $Deep = [$Deep]; }
            $Recursive = [];
            $Recursive['self'] = &$Recursive;
            foreach ([[new stdClass()], [INF], [NAN], [str_repeat('x', DocumentCodec::MAX_BYTES + 1)], $Deep, $Recursive] as $Invalid) {
                try { $B->Save('valid', 1, $Invalid); self::fail('Expected invalid data rejection.'); }
                catch (InvalidArgumentException) { self::assertSame(['revision' => 1, 'data' => ['original' => true]], $A->Load('valid')); }
            }
            foreach ([-1, PHP_INT_MAX] as $Revision) {
                try { $A->Save('valid', $Revision, []); self::fail('Expected invalid revision.'); }
                catch (InvalidArgumentException) { self::assertSame(1, $A->Load('valid')['revision']); }
            }
            foreach (['../escape', '', str_repeat('a', 101), 'a/b'] as $Key) {
                try { $A->Save($Key, 0, []); self::fail('Expected invalid key.'); }
                catch (InvalidArgumentException) { self::assertSame(1, $A->Load('valid')['revision']); }
            }
        });
    }

    public function testSqlitePersistenceAcrossClosedConnections(): void
    {
        if (!extension_loaded('pdo_sqlite')) { $this->markTestSkipped('ext-pdo_sqlite missing'); }
        withTmp(static function (string $Directory): void {
            $Store = new SqliteStore(new PDO('sqlite:' . $Directory . '/state.sqlite'));
            $Store->InitializeSchema();
            $Store->Save('persisted', 0, ['hello' => 'world']);
            unset($Store);
            $Reopened = new SqliteStore(new PDO('sqlite:' . $Directory . '/state.sqlite'));
            self::assertSame(['revision' => 1, 'data' => ['hello' => 'world']], $Reopened->Load('persisted'));
            unset($Reopened);
        });
    }

    public function testPdoSchemaIsExplicitAndCallerTransactionsRemainOwnedByCaller(): void
    {
        if (!extension_loaded('pdo_sqlite')) { $this->markTestSkipped('ext-pdo_sqlite missing'); }
        $Database = new PDO('sqlite::memory:');
        $Store = new SqliteStore($Database);
        self::assertSame(0, (int)$Database->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'ender_documents'")->fetchColumn());
        $Store->InitializeSchema();
        $Database->beginTransaction();
        try {
            foreach ([static fn () => $Store->Load('test'), static fn () => $Store->Save('test', 0, []),
                static fn () => $Store->InitializeSchema()] as $Operation) {
                try { $Operation(); self::fail('Expected active transaction rejection.'); }
                catch (LogicException) { self::assertTrue($Database->inTransaction()); }
            }
        } finally { $Database->rollBack(); }
        self::assertSame(0, $Store->Load('test')['revision']);
        try { new MysqlStore($Database); self::fail('Expected wrong driver rejection.'); }
        catch (InvalidArgumentException) { self::assertSame(0, $Store->Load('test')['revision']); }
    }

    public function testCorruptJsonAndWrongKeyNeverBecomeEmptyDefaults(): void
    {
        withTmp(static function (string $Directory): void {
            $Store = new JsonStore($Directory);
            $Store->Save('corrupt', 0, []);
            $Path = $Directory . '/' . hash('sha256', 'corrupt') . '.json';
            foreach (['{', '{"format":1,"key":"other","revision":1,"data":[]}', str_repeat('x', 2097153)] as $Content) {
                file_put_contents($Path, $Content);
                try { $Store->Load('corrupt'); self::fail('Expected corruption rejection.'); }
                catch (RuntimeException) { self::assertSame($Content, file_get_contents($Path)); }
            }
        });
    }

    public function testFileStoreRejectsLinkedDocumentAndLockPaths(): void
    {
        if (PHP_OS_FAMILY === 'Windows') { $this->markTestSkipped('Symlink creation requires Windows privileges; covered on Linux.'); }
        withTmp(static function (string $Directory): void {
            $Target = $Directory . '/target';
            file_put_contents($Target, 'untouched');
            $Path = $Directory . '/' . hash('sha256', 'linked') . '.json';
            $Store = new JsonStore($Directory);
            foreach ([$Path, $Path . '.lock'] as $Link) {
                symlink($Target, $Link);
                try { $Store->Save('linked', 0, []); self::fail('Expected unsafe path rejection.'); }
                catch (RuntimeException) { self::assertSame('untouched', file_get_contents($Target)); }
                finally { unlink($Link); }
            }
        });
    }

    public function testYamlDependencyIsExplicit(): void
    {
        if (extension_loaded('yaml')) { self::assertTrue(true); return; }
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('requires ext-yaml');
        new YamlStore(sys_get_temp_dir());
    }

    public function testYamlRejectsMultipleDocumentsAndUnsafePhpDecoding(): void
    {
        if (!extension_loaded('yaml')) { $this->markTestSkipped('ext-yaml missing'); }
        withTmp(static function (string $Directory): void {
            $Store = new YamlStore($Directory);
            $Store->Save('yaml', 0, ['safe' => true]);
            $Path = $Directory . '/' . hash('sha256', 'yaml') . '.yaml';
            file_put_contents($Path, file_get_contents($Path) . "\n---\nextra: true\n");
            $Error = null;
            try { $Store->Load('yaml'); }
            catch (RuntimeException $Caught) { $Error = $Caught; }
            self::assertInstanceOf(RuntimeException::class, $Error, 'Multiple YAML documents must be rejected.');
            self::assertSame('Exactly one YAML document is required.', $Error->getMessage());
            $Previous = ini_get('yaml.decode_php');
            try {
                ini_set('yaml.decode_php', '1');
                try { $Store->Load('yaml'); self::fail('Expected unsafe decoder rejection.'); }
                catch (LogicException) { self::assertTrue(true); }
            } finally { ini_set('yaml.decode_php', $Previous); }
        });
    }

    private function WithStores(string $Backend, Closure $Test): void
    {
        if ($Backend === 'yaml' && !extension_loaded('yaml')) { $this->markTestSkipped('ext-yaml missing'); }
        if ($Backend === 'sqlite') {
            if (!extension_loaded('pdo_sqlite')) { $this->markTestSkipped('ext-pdo_sqlite missing'); }
            $Dsn = 'sqlite:file:ender-storage-' . bin2hex(random_bytes(6)) . '?mode=memory&cache=shared';
            $A = new SqliteStore(new PDO($Dsn));
            $A->InitializeSchema();
            $Test($A, new SqliteStore(new PDO($Dsn)));
            return;
        }
        withTmp(static function (string $Directory) use ($Backend, $Test): void {
            $Class = $Backend === 'json' ? JsonStore::class : YamlStore::class;
            $Test(new $Class($Directory), new $Class($Directory));
        });
    }
}