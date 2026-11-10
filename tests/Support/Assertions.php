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
        // On Windows, SQLite files remain locked until all PDO references are released.
        gc_collect_cycles();

        // Collect paths first: an open directory iterator can itself block rmdir on Windows.
        $Paths = [];
        $Files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($Dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($Files as $File) {
            $Paths[] = [$File->getPathname(), $File->isDir()];
        }
        unset($Files, $File);

        foreach ($Paths as [$Path, $IsDirectory]) {
            $Removed = false;
            for ($Attempt = 0; $Attempt < 10; $Attempt++) {
                $Removed = $IsDirectory ? @rmdir($Path) : @unlink($Path);
                if ($Removed) {
                    break;
                }
                gc_collect_cycles();
                usleep(50_000);
            }
            if (!$Removed) {
                throw new \RuntimeException('Unable to clean temporary test path: ' . $Path);
            }
        }
        if (!@rmdir($Dir)) {
            throw new \RuntimeException('Unable to clean temporary test directory: ' . $Dir);
        }
    }
}
