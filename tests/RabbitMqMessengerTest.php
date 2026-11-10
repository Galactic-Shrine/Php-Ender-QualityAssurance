<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use GalacticShrine\Ender\Bridge\RabbitMqMessenger\RabbitMqTransport;
use GalacticShrine\Ender\Bridge\RabbitMqMessenger\RabbitMqChannelInterface;
use GalacticShrine\Ender\Bridge\RabbitMqMessenger\RabbitMqDelivery;
use GalacticShrine\Ender\Messenger\EnvelopeFactory;
use GalacticShrine\Ender\Messenger\Serialization\JsonMessageCodec;
use function GalacticShrine\Ender\Tests\Support\TestIds;
use function GalacticShrine\Ender\Tests\Support\throws;

final class RabbitMqMessengerTest extends TestCase
{
    public function testPublishConsumeAckAndNegativeAck(): void
    {
        $Channel = new class implements RabbitMqChannelInterface {
            public array $Queue = [];
            public array $Acknowledged = [];
            public array $Rejected = [];
            private int $Number = 0;
            public function DeclareDurableQueue(string $Queue): void {}
            public function Publish(string $Queue, string $Body): void { $this->Queue[] = new RabbitMqDelivery((string) ++$this->Number, $Body); }
            public function Pull(string $Queue): ?RabbitMqDelivery { return array_shift($this->Queue); }
            public function Acknowledge(string $Receipt): void { $this->Acknowledged[] = $Receipt; }
            public function NegativeAcknowledge(string $Receipt, bool $Requeue): void { $this->Rejected[] = [$Receipt, $Requeue]; }
        };
        $Ids = TestIds();
        $Transport = new RabbitMqTransport($Channel, $Ids, $this->Codec());
        $Factory = new EnvelopeFactory($Ids);
        $Transport->Send($Factory->Wrap(new ExampleOrderMessage(7, 'open')));
        $Transport->Send($Factory->Wrap(new ExampleOrderMessage(8, 'closed')));
        $First = $Transport->Receive();
        self::assertNotNull($First);
        self::assertSame('open', $First->Message->Status);
        $Transport->Acknowledge($First);
        $Second = $Transport->Receive();
        self::assertNotNull($Second);
        $Transport->Reject($Second, false);
        self::assertSame(['1'], $Channel->Acknowledged);
        self::assertSame([['2', false]], $Channel->Rejected);
        self::assertNull($Transport->Receive());
        throws(LogicException::class, static fn () => $Transport->Acknowledge($First));
    }

    public function testMalformedMessagesAreRejected(): void
    {
        $Channel = new class implements RabbitMqChannelInterface {
            public array $Rejected = [];
            public function DeclareDurableQueue(string $Queue): void {}
            public function Publish(string $Queue, string $Body): void {}
            public function Pull(string $Queue): ?RabbitMqDelivery { return new RabbitMqDelivery('44', '{oops'); }
            public function Acknowledge(string $Receipt): void {}
            public function NegativeAcknowledge(string $Receipt, bool $Requeue): void { $this->Rejected[] = [$Receipt, $Requeue]; }
        };
        $Transport = new RabbitMqTransport($Channel, TestIds(), $this->Codec());
        throws(RuntimeException::class, static fn () => $Transport->Receive());
        self::assertSame([['44', false]], $Channel->Rejected);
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
