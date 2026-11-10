<?php

declare(strict_types=1);

final readonly class ExampleOrderMessage
{
    public function __construct(public int $Number, public string $Status) {}
}

