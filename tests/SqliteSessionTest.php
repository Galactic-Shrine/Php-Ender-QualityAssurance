<?php

declare(strict_types=1);

use GalacticShrine\Ender\Bridge\SQLiteSession\SqliteSessionStorage;
use GalacticShrine\Ender\Session\Exception\SessionConflictException;
use GalacticShrine\Ender\Session\SessionManager;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\withTmp;

final class SqliteSessionTest extends TestCase
{
    public function testSessionPersistsAcrossConnectionsAndCanBePruned(): void
    {
        if (!extension_loaded('pdo_sqlite')) { $this->markTestSkipped('ext-pdo_sqlite is not installed'); }
        withTmp(static function (string $Directory): void {
            $Path = $Directory . '/sessions.db';
            $Now = 2000;
            $Clock = static function () use (&$Now): int { return $Now; };
            $ConnectionA = new PDO('sqlite:' . $Path);
            $ConnectionB = new PDO('sqlite:' . $Path);
            $StoreA = new SqliteSessionStorage($ConnectionA);
            $StoreB = new SqliteSessionStorage($ConnectionB);
            $A = new SessionManager($StoreA, 60, Clock: $Clock);
            $B = new SessionManager($StoreB, 60, Clock: $Clock);
            $Session = $A->Start();
            $Session->Set('language', 'fr');
            $A->Save($Session);
            self::assertSame(1, $Session->Revision());
            self::assertSame('fr', $B->Start($Session->Id())->Get('language'));
            $Now = 2060;
            self::assertSame(1, $StoreB->PruneExpired($Now));
            self::assertTrue($A->Start($Session->Id())->IsNew());
            unset($Session, $A, $B, $StoreA, $StoreB, $ConnectionA, $ConnectionB);
        });
    }

    public function testConcurrentWritesFailInsteadOfSilentlyLosingChanges(): void
    {
        if (!extension_loaded('pdo_sqlite')) { $this->markTestSkipped('ext-pdo_sqlite is not installed'); }
        $Connection = new PDO('sqlite::memory:');
        $Storage = new SqliteSessionStorage($Connection);
        $ManagerA = new SessionManager($Storage);
        $ManagerB = new SessionManager($Storage);
        $First = $ManagerA->Start();
        $ManagerA->Save($First);
        $Stale = $ManagerB->Start($First->Id());
        $First->Set('winner', 'first');
        $ManagerA->Save($First);
        $Stale->Set('winner', 'stale');
        try { $ManagerB->Save($Stale); self::fail('Stale write should fail'); }
        catch (SessionConflictException) {}
        self::assertSame('first', $ManagerA->Start($First->Id())->Get('winner'));
    }

    public function testStaleSessionCannotResurrectAfterLogout(): void
    {
        if (!extension_loaded('pdo_sqlite')) { $this->markTestSkipped('ext-pdo_sqlite is not installed'); }
        $Storage = new SqliteSessionStorage(new PDO('sqlite::memory:'));
        $Manager = new SessionManager($Storage);
        $Session = $Manager->Start();
        $Manager->Save($Session);
        $Stale = $Manager->Start($Session->Id());
        $OldId = $Session->Id();
        $Manager->Invalidate($Session);

        self::assertNotSame($OldId, $Session->Id());
        self::assertNull($Storage->Read($OldId), 'Logout must delete the old session.');
        self::assertTrue($Manager->Start($OldId)->IsNew());

        // A stale read-only request must be a no-op, not a conflict or a recreation.
        self::assertFalse($Stale->IsDirty());
        $Manager->Save($Stale);
        self::assertNull($Storage->Read($OldId), 'A read-only stale request recreated the revoked session.');

        // A stale request that attempts a write must be rejected by SQLite CAS.
        $Stale->Set('attempt', 'write');
        try {
            $Manager->Save($Stale);
            self::fail('A stale write to a revoked session should be rejected.');
        } catch (SessionConflictException) {
            self::assertNull($Storage->Read($OldId), 'A stale write recreated the revoked session.');
        }
    }

    public function testInMemoryStorageEnforcesConcurrentSessionRevision(): void
    {
        $Store = new \GalacticShrine\Ender\Session\Storage\InMemorySessionStorage();
        $Manager = new SessionManager($Store);
        $Session = $Manager->Start();
        $Manager->Save($Session);
        $Stale = $Manager->Start($Session->Id());
        $Session->Set('value', 'fresh');
        $Manager->Save($Session);
        self::assertSame(2, $Session->Revision());
        $Stale->Set('value', 'old');
        try { $Manager->Save($Stale); self::fail('Lost update was not detected.'); }
        catch (SessionConflictException) {}
        self::assertSame('fresh', $Manager->Start($Session->Id())->Get('value'));
    }

    public function testConcurrentReadOnlyRequestsDoNotConflictOrExtendSessionLifetime(): void
    {
        $Now = 1000;
        $Clock = static function () use (&$Now): int { return $Now; };
        $Storage = new \GalacticShrine\Ender\Session\Storage\InMemorySessionStorage();
        $Manager = new SessionManager($Storage, 30, Clock: $Clock);
        $Session = $Manager->Start();
        $Session->Set('locale', 'fr');
        $Manager->Save($Session);
        $First = $Manager->Start($Session->Id());
        $Second = $Manager->Start($Session->Id());
        self::assertFalse($First->IsDirty());
        $Now = 1010;
        $Manager->Save($First);
        $Manager->Save($Second);
        self::assertSame(1, $Storage->Read($Session->Id())->Revision);
        self::assertSame(1030, $Storage->Read($Session->Id())->ExpiresAt);
    }

    public function testRevokedMemorySessionCannotBeResurrected(): void
    {
        $Manager = new SessionManager(new \GalacticShrine\Ender\Session\Storage\InMemorySessionStorage());
        $Session = $Manager->Start();
        $Manager->Save($Session);
        $Stale = $Manager->Start($Session->Id());
        $Manager->Invalidate($Session);
        $Manager->Save($Stale); // Read-only stale request is a no-op.
        self::assertNull($Manager->Start($Stale->Id())->Get('missing'));
        $Stale->Set('attempt', 'write');
        try { $Manager->Save($Stale); self::fail('Revoked session was resurrected.'); }
        catch (SessionConflictException) {}
    }
}
