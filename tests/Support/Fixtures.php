<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\Tests\Support;

use GalacticShrine\Ender\Contracts\Identity\IdentifierFactoryInterface;
use GalacticShrine\Ender\Contracts\Identity\IdentifierInterface;

/** A small isolated ID factory; the standard application binds the real GsId provider. */
function TestIds(): IdentifierFactoryInterface
{
    return new class implements IdentifierFactoryInterface {
        private int $Number = 0;
        public function Generate(): IdentifierInterface
        {
            return $this->FromString('test-' . ++$this->Number);
        }
        public function FromString(string $Value): IdentifierInterface
        {
            return new readonly class($Value) implements IdentifierInterface {
                public function __construct(private string $Value) {}
                public function GetType(): string { return 'test'; }
                public function ToStorageString(): string { return $this->Value; }
                public function __toString(): string { return $this->Value; }
            };
        }
    };
}
