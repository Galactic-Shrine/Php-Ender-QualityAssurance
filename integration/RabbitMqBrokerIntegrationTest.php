<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use GalacticShrine\Ender\Bridge\RabbitMqMessenger\RabbitMqTransport;
use GalacticShrine\Ender\Bridge\RabbitMqMessenger\PhpAmqpLibChannel;
use GalacticShrine\Ender\Messenger\EnvelopeFactory;
use GalacticShrine\Ender\Messenger\Serialization\JsonMessageCodec;
use function GalacticShrine\Ender\Tests\Support\TestIds;

final class RabbitMqBrokerIntegrationTest extends TestCase
{
    public function testRealAmqpMessageAcknowledgement(): void
    {
        $Host = getenv('ENDER_TEST_AMQP_HOST');
        if (!is_string($Host) || $Host === '' || !class_exists(\PhpAmqpLib\Connection\AMQPStreamConnection::class)) {
            $this->markTestSkipped('Set ENDER_TEST_AMQP_HOST and install php-amqplib/php-amqplib ^3.7.');
        }
        $Connection = new \PhpAmqpLib\Connection\AMQPStreamConnection(
            $Host,
            (int) (getenv('ENDER_TEST_AMQP_PORT') ?: 5672),
            (string) (getenv('ENDER_TEST_AMQP_USER') ?: 'guest'),
            (string) (getenv('ENDER_TEST_AMQP_PASSWORD') ?: 'guest'),
            (string) (getenv('ENDER_TEST_AMQP_VHOST') ?: '/'),
        );
        $Channel = $Connection->channel();
        $Queue = 'ender.integration.' . bin2hex(random_bytes(5));
        try {
            $Codec = new JsonMessageCodec();
            $Codec->Register('order.created', ExampleOrderMessage::class,
                static fn (ExampleOrderMessage $Msg): array => ['number' => $Msg->Number, 'status' => $Msg->Status],
                static fn (array $D): ExampleOrderMessage => new ExampleOrderMessage($D['number'], $D['status']));
            $Ids = TestIds();
            $Transport = new RabbitMqTransport(new PhpAmqpLibChannel($Channel), $Ids, $Codec, $Queue);
            $Transport->Send((new EnvelopeFactory($Ids))->Wrap(new ExampleOrderMessage(3, 'sent')));
            $Received = $Transport->Receive();
            self::assertNotNull($Received);
            self::assertSame(3, $Received->Message->Number);
            $Transport->Acknowledge($Received);
            self::assertNull($Transport->Receive());
        } finally {
            $Channel->queue_delete($Queue);
            $Channel->close();
            $Connection->close();
        }
    }
}
