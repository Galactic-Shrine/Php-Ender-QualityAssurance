<?php
declare(strict_types=1);

use GalacticShrine\Ender\Storage\Exception\StorageConflictException;
use GalacticShrine\Ender\Storage\VersionedStoreInterface;
use PHPUnit\Framework\Assert;

/** Shared assertions run against the real JSON, YAML, SQLite and MySQL backends. */
final class StorageContract
{
    public static function Verify(VersionedStoreInterface $A, VersionedStoreInterface $B, string $Key): void
    {
        $Data = ['text' => 'Étoiles 🌌', 'integer' => 42, 'float' => 1.25, 'whole_float' => 1.0,
            'numeric_string' => '0012', 'date_string' => '2026-11-15', 'bool' => false, 'null' => null,
            'list' => [1, 'two', true], 'nested' => ['empty' => [], 'line' => "first\nsecond"]];
        Assert::assertSame(['revision' => 0, 'data' => []], $A->Load($Key));
        Assert::assertSame(0, $B->Load($Key)['revision']);
        Assert::assertSame(1, $A->Save($Key, 0, $Data));
        Assert::assertSame(['revision' => 1, 'data' => $Data], $B->Load($Key));
        self::Conflict(static fn () => $B->Save($Key, 0, ['lost' => true]));
        Assert::assertSame($Data, $A->Load($Key)['data']);
        Assert::assertSame(2, $B->Save($Key, 1, ['winner' => true]));
        self::Conflict(static fn () => $A->Save($Key, 1, []));
        Assert::assertSame(['winner' => true], $A->Load($Key)['data']);
        Assert::assertSame(3, $A->Save($Key, 2, []));
        Assert::assertSame(['revision' => 3, 'data' => []], $B->Load($Key));
        self::Conflict(static fn () => $B->Save($Key . '-missing', 1, []));
        Assert::assertSame(0, $B->Load($Key . '-missing')['revision']);
        Assert::assertSame(1, $A->Save($Key . '-Case', 0, ['case' => 'upper']));
        Assert::assertSame(1, $B->Save($Key . '-case', 0, ['case' => 'lower']));
        Assert::assertSame('upper', $B->Load($Key . '-Case')['data']['case']);
        Assert::assertSame('lower', $A->Load($Key . '-case')['data']['case']);
    }

    public static function Conflict(Closure $Operation): void
    {
        try { $Operation(); Assert::fail('Expected revision conflict.'); }
        catch (StorageConflictException) { Assert::assertTrue(true); }
    }
}
