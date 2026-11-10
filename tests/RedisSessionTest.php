<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use GalacticShrine\Ender\Bridge\RedisSession\RedisSessionStorage;
use GalacticShrine\Ender\Session\SessionManager;
use GalacticShrine\Ender\Session\SessionRecord;
use GalacticShrine\Ender\Session\Exception\SessionConflictException;
use GalacticShrine\Ender\Tests\Support\FakeRedisClient;
use function GalacticShrine\Ender\Tests\Support\throws;

final class RedisSessionTest extends TestCase
{
    public function testSessionRedisCasAcrossTwoStorageInstances(): void
    {
        $Redis = new FakeRedisClient();
        $One = new RedisSessionStorage($Redis);
        $Two = new RedisSessionStorage($Redis);
        $Id = str_repeat('a', 64);
        $Record = new SessionRecord($Id, ['who' => 'first'], time() + 300);
        self::assertSame(1, $One->WriteIfUnchanged($Record, null));
        self::assertSame('first', $Two->Read($Id)?->Values['who']);
        self::assertSame(2, $Two->WriteIfUnchanged(new SessionRecord($Id, ['who' => 'second'], time() + 300), 1));
        self::assertSame(2, $One->Read($Id)?->Revision);
        throws(SessionConflictException::class, static fn () => $One->WriteIfUnchanged($Record, 1));
        throws(SessionConflictException::class, static fn () => $One->WriteIfUnchanged($Record, null));
    }

    public function testRevokedRedisSessionCannotBeResurrected(): void
    {
        $Redis = new FakeRedisClient();
        $Storage = new RedisSessionStorage($Redis);
        $Counter = 0;
        $GenerateId = static function () use (&$Counter): string {
            return str_pad(dechex(++$Counter), 64, 'a', STR_PAD_LEFT);
        };
        $Manager = new SessionManager($Storage, GenerateId: $GenerateId);
        $Current = $Manager->Start();
        $Current->Set('logged_in', true);
        $Manager->Save($Current);
        $Stale = $Manager->Start($Current->Id());
        $OldId = $Current->Id();
        $Manager->Invalidate($Current);
        self::assertNull($Storage->Read($OldId));
        $Manager->Save($Stale); // Read-only stale request cannot create a session.
        self::assertNull($Storage->Read($OldId));
        $Stale->Set('logged_in', false);
        throws(SessionConflictException::class, static fn () => $Manager->Save($Stale));
        self::assertNull($Storage->Read($OldId));
    }

    public function testInvalidSessionIdsAndUnconditionalWritesAreRejected(): void
    {
        $Storage = new RedisSessionStorage(new FakeRedisClient());
        throws(InvalidArgumentException::class, static fn () => $Storage->Read('unsafe/id'));
        throws(LogicException::class, static fn () => $Storage->Write(new SessionRecord(str_repeat('a', 64), [], time() + 60)));
        throws(InvalidArgumentException::class, static fn () => $Storage->WriteIfUnchanged(new SessionRecord(str_repeat('b', 64), [], time() - 1), null));
    }
}
