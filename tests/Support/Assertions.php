<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\Tests\Support;

use Closure;
use PHPUnit\Framework\Assert;
use Throwable;

/** Compatibility assertions for the alpha.2 scenarios, executed by PHPUnit. */
function same(mixed $Actual, mixed $Expected): void
{
    Assert::assertSame($Expected, $Actual);
}

function check(bool $Result, string $Message = 'Check failed'): void
{
    Assert::assertTrue($Result, $Message);
}

/** @param class-string<Throwable> $Expected */
function throws(string $Expected, Closure $Callback): void
{
    try {
        $Callback();
    } catch (Throwable $Error) {
        Assert::assertInstanceOf($Expected, $Error);
        return;
    }
    Assert::fail('Expected exception ' . $Expected . ' but none was thrown.');
}

function sampleDir(): string
{
    return dirname(__DIR__, 2) . '/src/GalacticShrine/Ender/Component/TextManager/resources';
}

function withTmp(Closure $Callback): void
{
    $Dir = sys_get_temp_dir() . '/ender-test-' . bin2hex(random_bytes(8));
    if (!mkdir($Dir, 0700)) {
        throw new \RuntimeException('Could not create a test directory.');
    }
    try {
        $Callback($Dir);
    } finally {
        $Files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($Dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($Files as $File) {
            $File->isDir() ? rmdir($File->getPathname()) : unlink($File->getPathname());
        }
        rmdir($Dir);
    }
}
