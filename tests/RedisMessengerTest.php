<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use GalacticShrine\Ender\Bridge\RedisMessenger\RedisStreamTransport;
use GalacticShrine\Ender\Messenger\EnvelopeFactory;
use GalacticShrine\Ender\Messenger\Serialization\JsonMessageCodec;
use GalacticShrine\Ender\Tests\Support\FakeRedisClient;
use function GalacticShrine\Ender\Tests\Support\TestIds;
use function GalacticShrine\Ender\Tests\Support\throws;

final class RedisMessengerTest extends TestCase
{
    public function testMessageRoundTripWithExplicitCodec(): void
    {
        $Redis = new FakeRedisClient();
        $Ids = TestIds();
        $Transport = new RedisStreamTransport($Redis, $Ids, $this->Codec());
        $Transport->Send((new EnvelopeFactory($Ids))->Wrap(new ExampleOrderMessage(14, 'new')));
        $Envelope = $Transport->Receive();
        self::assertNotNull($Envelope);
        self::assertSame(14, $Envelope->Message->Number);
        $Transport->Acknowledge($Envelope);
        self::assertNull($Transport->Receive());
        throws(LogicException::class, static fn () => $Transport->Acknowledge($Envelope));
    }

    public function testReclaimedMessagesCannotBeAcknowledgedByOldOwner(): void
    {
        $Redis = new FakeRedisClient();
        $Ids = TestIds();
        $First = new RedisStreamTransport($Redis, $Ids, $this->Codec(), 'recover', 'workers', 'worker-a');
        $Second = new RedisStreamTransport($Redis, $Ids, $this->Codec(), 'recover', 'workers', 'worker-b');
        $First->Send((new EnvelopeFactory($Ids))->Wrap(new ExampleOrderMessage(15, 'queued')));
        $OldEnvelope = $First->Receive();
        self::assertNotNull($OldEnvelope);
        self::assertNull($Second->Receive());
        $Redis->AllowRecovery = true;
        $Recovered = $Second->Receive();
        self::assertNotNull($Recovered);
        self::assertSame(15, $Recovered->Message->Number);
        throws(LogicException::class, static fn () => $First->Acknowledge($OldEnvelope));
        $Second->Acknowledge($Recovered);
        self::assertNull($Second->Receive());
    }

    public function testRequeueRespectsMaximumAttemptsAndDeadLetters(): void
    {
        $Redis = new FakeRedisClient();
        $Ids = TestIds();
        $Transport = new RedisStreamTransport($Redis, $Ids, $this->Codec(), 'retry', MaxAttempts: 2);
        $Transport->Send((new EnvelopeFactory($Ids))->Wrap(new ExampleOrderMessage(16, 'queued')));
        $First = $Transport->Receive();
        self::assertNotNull($First);
        $Transport->Reject($First, true);
        $Second = $Transport->Receive();
        self::assertNotNull($Second);
        $Transport->Reject($Second, true);
        self::assertNull($Transport->Receive());
        self::assertSame(1, count($Redis->Streams['ender:{retry}:dead'] ?? []));
    }

    public function testCannotRegisterUntrustedQueueNames(): void
    {
        $Redis = new FakeRedisClient();
        $Ids = TestIds();
        throws(InvalidArgumentException::class,
            fn () => new RedisStreamTransport($Redis, $Ids, $this->Codec(), 'bad queue name'));
    }

    private function Codec(): JsonMessageCodec
    {
        $Codec = new JsonMessageCodec();
        $Codec->Register('order.created', ExampleOrderMessage::class,
            static fn (ExampleOrderMessage $Message): array => ['number' => $Message->Number, 'status' => $Message->Status],
            static fn (array $Data): ExampleOrderMessage => new ExampleOrderMessage($Data['number'], $Data['status']));
        return $Codec;
    }
}
