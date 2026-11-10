<?php

declare(strict_types=1);

use GalacticShrine\Ender\Bridge\SQLiteMessenger\SqliteTransport;
use GalacticShrine\Ender\Messenger\EnvelopeFactory;
use GalacticShrine\Ender\Messenger\MessageBus;
use GalacticShrine\Ender\Messenger\Serialization\JsonMessageCodec;
use GalacticShrine\Ender\Worker\Worker;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\TestIds;
use function GalacticShrine\Ender\Tests\Support\withTmp;
use function GalacticShrine\Ender\Tests\Support\throws;

final class SqliteMessengerTest extends TestCase
{
    private function CheckExtension(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('ext-pdo_sqlite required for persistent transport tests');
        }
    }

    public function testPersistentQueueSurvivesIndependentConnections(): void
    {
        $this->CheckExtension();
        withTmp(function (string $Directory): void {
            $Database = $Directory . '/queue.db';
            $Ids = TestIds();
            $Clock = static fn (): int => 1000;
            $Producer = new SqliteTransport(new PDO('sqlite:' . $Database), $Ids, $this->Codec(), Clock: $Clock);
            try {
                $Envelope = (new EnvelopeFactory($Ids))->Wrap(new ExampleOrderMessage(17, 'created'));
                $Producer->Send($Envelope);
                self::assertSame(1, $Producer->Count());
                $Consumer = new SqliteTransport(new PDO('sqlite:' . $Database), $Ids, $this->Codec(), Clock: $Clock);
                $Fetched = $Consumer->Receive();
                self::assertNotNull($Fetched);
                self::assertSame($Envelope->Id->ToStorageString(), $Fetched->Id->ToStorageString());
                self::assertSame(17, $Fetched->Message->Number);
                self::assertSame(0, $Producer->Count());
                $Consumer->Acknowledge($Fetched);
                self::assertNull($Producer->Receive());
            } finally {
                unset($Producer, $Consumer);
                gc_collect_cycles();
            }
        });
    }

    public function testExpiredLeaseCanBeRecoveredButOriginalOwnerCannotAcknowledge(): void
    {
        $this->CheckExtension();

        // This scenario tests competing transport instances and claim tokens, not
        // persistence across database connections (covered by the preceding test).
        // A shared in-memory PDO connection also prevents PHPUnit/Windows from
        // keeping a temporary .db file locked while exception traces are retained.
        $Database = new PDO('sqlite::memory:');
        $Now = 100;
        $Clock = static function () use (&$Now): int { return $Now; };
        $Ids = TestIds();
        $A = new SqliteTransport($Database, $Ids, $this->Codec(), VisibilityTimeout: 5, Clock: $Clock);
        $B = new SqliteTransport($Database, $Ids, $this->Codec(), VisibilityTimeout: 5, Clock: $Clock);

        $A->Send((new EnvelopeFactory($Ids))->Wrap(new ExampleOrderMessage(2, 'ready')));
        $ClaimA = $A->Receive();
        self::assertNotNull($ClaimA);
        self::assertNull($B->Receive());

        $Now += 6;
        $ClaimB = $B->Receive();
        self::assertNotNull($ClaimB);
        self::assertSame($ClaimA->Id->ToStorageString(), $ClaimB->Id->ToStorageString());
        throws(LogicException::class, static fn () => $A->Acknowledge($ClaimA));
        $B->Acknowledge($ClaimB);
        self::assertNull($A->Receive());
    }

    public function testRejectAndMaxAttemptsProduceDeadLetters(): void
    {
        $this->CheckExtension();
        $Ids = TestIds();
        $Q = new SqliteTransport(new PDO('sqlite::memory:'), $Ids, $this->Codec(), MaxAttempts: 2);
        $Q->Send((new EnvelopeFactory($Ids))->Wrap(new ExampleOrderMessage(3, 'failed')));
        $First = $Q->Receive();
        $Q->Reject($First, true);
        $Second = $Q->Receive();
        $Q->Reject($Second, true);
        self::assertSame(1, $Q->DeadLetterCount());
        self::assertSame(0, $Q->Count());
        self::assertNull($Q->Receive());
    }

    public function testWorkerProcessesPersistentMessageWithoutUnserialize(): void
    {
        $this->CheckExtension();
        $Ids = TestIds();
        $Codec = $this->Codec();
        $Transport = new SqliteTransport(new PDO('sqlite::memory:'), $Ids, $Codec);
        $Transport->Send((new EnvelopeFactory($Ids))->Wrap(new ExampleOrderMessage(9, 'queued')));
        $Bus = new MessageBus();
        $Seen = [];
        $Bus->Register(ExampleOrderMessage::class, static function (ExampleOrderMessage $Message) use (&$Seen): void {
            $Seen[] = $Message->Number;
        });
        $Report = (new Worker($Bus))->Run($Transport);
        self::assertSame(1, $Report->Processed);
        self::assertSame(0, $Report->Failed);
        self::assertSame([9], $Seen);
        self::assertSame(0, $Transport->Count());
    }


    public function testMissingDecoderReleasesClaimForLaterRecovery(): void
    {
        $this->CheckExtension();
        $Ids = TestIds();
        $Database = new PDO('sqlite::memory:');
        $Sender = new SqliteTransport($Database, $Ids, $this->Codec());
        $Sender->Send((new EnvelopeFactory($Ids))->Wrap(new ExampleOrderMessage(12, 'saved')));
        $Receiver = new SqliteTransport($Database, $Ids, new JsonMessageCodec());
        throws(InvalidArgumentException::class, static fn () => $Receiver->Receive());
        self::assertSame(1, $Sender->Count());
        $FixedReceiver = new SqliteTransport($Database, $Ids, $this->Codec());
        $Message = $FixedReceiver->Receive();
        self::assertNotNull($Message);
        self::assertSame(12, $Message->Message->Number);
        $FixedReceiver->Acknowledge($Message);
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
