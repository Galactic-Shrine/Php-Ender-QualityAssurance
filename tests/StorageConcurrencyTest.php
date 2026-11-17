<?php
declare(strict_types=1);

use GalacticShrine\Ender\Storage\JsonStore;
use GalacticShrine\Ender\Storage\YamlStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\withTmp;

final class StorageConcurrencyTest extends TestCase
{
    public static function Formats(): array { return [['json'], ['yaml']]; }

    #[DataProvider('Formats')]
    public function testOnlyOneProcessCanCommitTheSameRevision(string $Format): void
    {
        if ($Format === 'yaml' && !extension_loaded('yaml')) { $this->markTestSkipped('ext-yaml missing'); }
        if (!function_exists('proc_open')) { $this->markTestSkipped('proc_open required'); }
        withTmp(static function (string $Directory) use ($Format): void {
            $Workers = [];
            try {
                foreach (['first', 'second'] as $Id) {
                    $Process = proc_open([PHP_BINARY, __DIR__ . '/Support/storage-writer.php', $Format, $Directory, $Id],
                        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $Pipes);
                    self::assertIsResource($Process);
                    fclose($Pipes[0]);
                    $Workers[] = [$Process, $Pipes];
                }
                $Deadline = microtime(true) + 10;
                while (!is_file($Directory . '/first.ready') || !is_file($Directory . '/second.ready')) {
                    if (microtime(true) > $Deadline) { self::fail('Workers did not reach the race barrier.'); }
                    usleep(10000);
                    clearstatcache();
                }
                file_put_contents($Directory . '/go', 'go');
                $Outcomes = [];
                foreach ($Workers as [$Process, $Pipes]) {
                    $Outcomes[] = stream_get_contents($Pipes[1]);
                    $Errors = stream_get_contents($Pipes[2]);
                    fclose($Pipes[1]);
                    fclose($Pipes[2]);
                    self::assertSame(0, proc_close($Process), $Errors);
                }
                $Workers = [];
                sort($Outcomes);
                self::assertSame(['conflict', 'saved'], $Outcomes);
                $Store = $Format === 'json' ? new JsonStore($Directory) : new YamlStore($Directory);
                $Snapshot = $Store->Load('race');
                self::assertSame(1, $Snapshot['revision']);
                self::assertContains($Snapshot['data']['writer'], ['first', 'second']);
            } finally {
                foreach ($Workers as [$Process, $Pipes]) {
                    if (is_resource($Process)) { proc_terminate($Process); }
                    foreach ($Pipes as $Pipe) { if (is_resource($Pipe)) { fclose($Pipe); } }
                    if (is_resource($Process)) { proc_close($Process); }
                }
            }
        });
    }
}