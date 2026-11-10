<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use GalacticShrine\Ender\Bridge\RedisClient\PhpRedisClient;
use GalacticShrine\Ender\Bridge\RedisMessenger\RedisStreamTransport;
use GalacticShrine\Ender\Bridge\RedisSession\RedisSessionStorage;
use GalacticShrine\Ender\Messenger\EnvelopeFactory;
use GalacticShrine\Ender\Messenger\Serialization\JsonMessageCodec;
use GalacticShrine\Ender\Session\Exception\SessionConflictException;
use GalacticShrine\Ender\Session\SessionRecord;
use function GalacticShrine\Ender\Tests\Support\TestIds;
use function GalacticShrine\Ender\Tests\Support\throws;

final class RedisBrokerIntegrationTest extends TestCase
{
    public function testRealRedisStreamsAndSessions(): void
    {
        $Host = getenv('ENDER_TEST_REDIS_HOST');
        if (!is_string($Host) || $Host === '' || !class_exists('Redis')) {
            $this->markTestSkipped('Set ENDER_TEST_REDIS_HOST and install ext-redis to run.');
        }
        $Native = new Redis();
        $Native->connect($Host, (int) (getenv('ENDER_TEST_REDIS_PORT') ?: 6379), 2.0);
        $Password = getenv('ENDER_TEST_REDIS_PASSWORD');
        if (is_string($Password) && $Password !== '') { $Native->auth($Password); }
        $Redis = new PhpRedisClient($Native);
        $Suffix = bin2hex(random_bytes(5));
        $Queue = 'ender-live-' . $Suffix;
        $Prefix = 'ender:integration:session:' . $Suffix . ':';
        $Stream = 'ender:{' . $Queue . '}:stream';
        $Dead = 'ender:{' . $Queue . '}:dead';
        $SessionId = str_repeat('b', 64);
        try {
            $Storage = new RedisSessionStorage($Redis, $Prefix);
            $Record = new SessionRecord($SessionId, ['role' => 'player'], time() + 300);
            self::assertSame(1, $Storage->WriteIfUnchanged($Record, null));
            self::assertSame(1, $Storage->Read($SessionId)?->Revision);
            $Storage->Delete($SessionId);
            throws(SessionConflictException::class, static fn () => $Storage->WriteIfUnchanged($Record, 1));

            $Codec = new JsonMessageCodec();
            $Codec->Register('order.created', ExampleOrderMessage::class,
                static fn (ExampleOrderMessage $Msg): array => ['number' => $Msg->Number, 'status' => $Msg->Status],
                static fn (array $D): ExampleOrderMessage => new ExampleOrderMessage($D['number'], $D['status']));
            $Ids = TestIds();
            $A = new RedisStreamTransport($Redis, $Ids, $Codec, $Queue, 'group', 'worker1');
            $B = new RedisStreamTransport($Redis, $Ids, $Codec, $Queue, 'group', 'worker2');
            $A->Send((new EnvelopeFactory($Ids))->Wrap(new ExampleOrderMessage(2, 'sent')));
            $Received = $B->Receive();
            self::assertNotNull($Received);
            self::assertSame(2, $Received->Message->Number);
            $B->Acknowledge($Received);
            self::assertNull($A->Receive());
        } finally {
            $Native->del($Stream, $Dead, $Prefix . $SessionId);
            $Native->close();
        }
    }
}
