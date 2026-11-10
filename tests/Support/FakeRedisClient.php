<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\Tests\Support;

use GalacticShrine\Ender\Bridge\RedisClient\RedisClientInterface;
use RuntimeException;

/** In-memory command double, not a substitute for Redis Lua/network integration tests. */
final class FakeRedisClient implements RedisClientInterface
{
    /** @var array<string,string> */
    public array $Sessions = [];
    /** @var array<string, array<string,array<string,string>>> */
    public array $Streams = [];
    /** @var array<string, array<string,string>> */
    public array $Pending = [];
    /** @var array<string,bool> */
    public array $Groups = [];
    public bool $AllowRecovery = false;
    private int $Next = 0;

    public function Command(string $Name, string ...$Arguments): mixed
    {
        switch (strtoupper($Name)) {
            case 'GET':
                return $this->Sessions[$Arguments[0]] ?? false;
            case 'DEL':
                $Exists = isset($this->Sessions[$Arguments[0]]);
                unset($this->Sessions[$Arguments[0]]);
                return (int) $Exists;
            case 'EVAL':
                if (str_contains($Arguments[0], 'EXPIREAT')) { return $this->SessionCas($Arguments); }
                return $this->StreamEval($Arguments);
            case 'XGROUP':
                $Key = $Arguments[1] . '|' . $Arguments[2];
                if (isset($this->Groups[$Key])) { throw new RuntimeException('BUSYGROUP'); }
                $this->Groups[$Key] = true;
                return 'OK';
            case 'XADD':
                return $this->Add($Arguments[0], array_slice($Arguments, 2));
            case 'XAUTOCLAIM':
                $Key = $Arguments[0];
                if ($this->AllowRecovery) {
                    foreach ($this->Pending[$Key] ?? [] as $Id => $_Owner) {
                        if (!isset($this->Streams[$Key][$Id])) { continue; }
                        $this->Pending[$Key][$Id] = $Arguments[2];
                        $this->AllowRecovery = false;
                        return ['0-0', [[$Id, $this->Flat($this->Streams[$Key][$Id])]], []];
                    }
                }
                return ['0-0', [], []];
            case 'XREADGROUP':
                $Key = $Arguments[6];
                $Owner = $Arguments[2];
                foreach ($this->Streams[$Key] ?? [] as $Id => $Fields) {
                    if (isset($this->Pending[$Key][$Id])) { continue; }
                    $this->Pending[$Key][$Id] = $Owner;
                    return [[$Key, [[$Id, $this->Flat($Fields)]]]];
                }
                return false;
            default:
                throw new RuntimeException('Unexpected fake Redis command ' . $Name);
        }
    }

    private function SessionCas(array $Arguments): int
    {
        $Key = $Arguments[2];
        $Expected = (int) $Arguments[3];
        $Current = isset($this->Sessions[$Key]) ? json_decode($this->Sessions[$Key], true) : null;
        if ($Expected === -1 ? $Current !== null : ($Current['revision'] ?? null) !== $Expected) {
            return 0;
        }
        $Revision = $Expected < 0 ? 1 : $Expected + 1;
        $Data = json_decode($Arguments[4], true);
        $Data['revision'] = $Revision;
        $this->Sessions[$Key] = json_encode($Data, JSON_THROW_ON_ERROR);
        return $Revision;
    }

    private function StreamEval(array $Arguments): int
    {
        $Move = str_contains($Arguments[0], 'ENDER_STREAM_MOVE_V1');
        $Stream = $Arguments[2];
        $Index = $Move ? 4 : 3;
        $Id = $Arguments[$Index + 1];
        $Consumer = $Arguments[$Index + 2];
        if (($this->Pending[$Stream][$Id] ?? null) !== $Consumer) { return 0; }
        if ($Move) {
            // Script ARGV: group, entryId, consumer, idType, idValue, type, payload, attempts.
            // Indexed above after EVAL, script, 2, source, destination.
            $Fields = array_slice($Arguments, 7);
            $this->Add($Arguments[3], [
                'id_type', $Fields[0], 'id_value', $Fields[1],
                'type', $Fields[2], 'payload', $Fields[3], 'attempts', $Fields[4],
            ]);
        }
        unset($this->Pending[$Stream][$Id], $this->Streams[$Stream][$Id]);
        return 1;
    }

    /** @param list<string> $Flat */
    private function Add(string $Key, array $Flat): string
    {
        $Id = (++$this->Next) . '-0';
        $Fields = [];
        for ($I = 0; $I < count($Flat); $I += 2) {
            $Fields[$Flat[$I]] = $Flat[$I + 1];
        }
        $this->Streams[$Key][$Id] = $Fields;
        return $Id;
    }

    private function Flat(array $Fields): array
    {
        $Flat = [];
        foreach ($Fields as $Key => $Value) { $Flat[] = $Key; $Flat[] = $Value; }
        return $Flat;
    }
}
