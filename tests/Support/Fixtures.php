<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\Tests\Support;

use GalacticShrine\Ender\Contracts\Identity\IdentifierFactoryInterface;
use GalacticShrine\Ender\Contracts\Identity\IdentifierInterface;
use GalacticShrine\Ender\Plugin\PluginInterface;
use GalacticShrine\Ender\Plugin\PluginContext;
use ArrayObject;
use RuntimeException;
use stdClass;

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

/** @param list<string> $Dependencies */
function TestPlugin(string $Name, array $Dependencies, ArrayObject $Log, bool $Fail = false): PluginInterface
{
    return new class($Name, $Dependencies, $Log, $Fail) implements PluginInterface {
        /** @param list<string> $Dependencies */
        public function __construct(
            private string $Name,
            private array $Dependencies,
            private ArrayObject $Log,
            private bool $Fail,
        ) {}
        public function GetName(): string { return $this->Name; }
        public function GetDependencies(): array { return $this->Dependencies; }
        public function Boot(PluginContext $Context): void
        {
            $this->Log->append('boot:' . $this->Name);
            $Name = $this->Name;
            $Log = $this->Log;
            $Context->Listen(stdClass::class, static function () use ($Log, $Name): void {
                $Log->append('event:' . $Name);
            });
            if ($this->Fail) { throw new RuntimeException('Simulated plugin error'); }
        }
        public function Shutdown(PluginContext $Context): void
        {
            $this->Log->append('stop:' . $this->Name);
        }
    };
}

