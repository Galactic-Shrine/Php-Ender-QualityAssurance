<?php

declare(strict_types=1);

use GalacticShrine\Ender\Messenger\Serialization\JsonMessageCodec;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\throws;

final class MessageCodecTest extends TestCase
{
    public function testJsonRoundTripUsesExplicitlyRegisteredMessages(): void
    {
        $Codec = $this->CreateCodec();
        $Encoded = $Codec->Encode(new ExampleOrderMessage(5, 'created'));
        self::assertSame('order.created', $Encoded['type']);
        self::assertSame(['number' => 5, 'status' => 'created'], json_decode($Encoded['payload'], true));
        $Decoded = $Codec->Decode($Encoded['type'], $Encoded['payload']);
        self::assertInstanceOf(ExampleOrderMessage::class, $Decoded);
        self::assertSame(5, $Decoded->Number);
        self::assertSame('created', $Decoded->Status);
    }

    public function testUnknownMessagesAndTypesAreRejected(): void
    {
        $Codec = $this->CreateCodec();
        throws(InvalidArgumentException::class, static fn () => $Codec->Encode(new stdClass()));
        throws(InvalidArgumentException::class, static fn () => $Codec->Decode('php.class', '{}'));
        throws(InvalidArgumentException::class, static fn () => $Codec->Decode('order.created', 'invalid json'));
        throws(InvalidArgumentException::class, static fn () => $Codec->Decode('order.created', 'null'));
    }

    public function testRegistrationChecksDuplicatesAndExplicitClass(): void
    {
        $Codec = $this->CreateCodec();
        throws(InvalidArgumentException::class, static fn () => $Codec->Register('order.created', stdClass::class, static fn (): array => [], static fn (): object => new stdClass()));
        throws(InvalidArgumentException::class, static fn () => $Codec->Register('order.other', ExampleOrderMessage::class, static fn (): array => [], static fn (): object => new stdClass()));
        throws(InvalidArgumentException::class, static fn () => $Codec->Register('../unsafe', stdClass::class, static fn (): array => [], static fn (): object => new stdClass()));
    }

    public function testDecoderCannotReturnDifferentClass(): void
    {
        $Codec = new JsonMessageCodec();
        $Codec->Register('order.created', ExampleOrderMessage::class,
            static fn (object $Message): array => [], static fn (array $Data): object => new stdClass());
        throws(InvalidArgumentException::class, static fn () => $Codec->Decode('order.created', '{}'));
    }

    private function CreateCodec(): JsonMessageCodec
    {
        $Codec = new JsonMessageCodec();
        $Codec->Register('order.created', ExampleOrderMessage::class,
            static fn (ExampleOrderMessage $Message): array => ['number' => $Message->Number, 'status' => $Message->Status],
            static fn (array $Data): ExampleOrderMessage => new ExampleOrderMessage($Data['number'], $Data['status']));
        return $Codec;
    }
}
