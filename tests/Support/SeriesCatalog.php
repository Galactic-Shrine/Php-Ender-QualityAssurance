<?php
declare(strict_types=1);

final class SeriesCatalog
{
    public const PACKAGE = 'test/series-feature';
    public const DEPENDENCY = 'test/series-dependency';

    /**
     * Writes progressively available series and returns an explicit validation profile per recipe.
     * @return array<string,array{sha256:string,versions:array<string,string>}>
     */
    public static function Write(string $Directory, bool $NewSeries = true): array
    {
        $Cases = ['1.2' => ['0.1.0', '^1.2', '1.2.3', 'original']];
        if ($NewSeries) {
            $Cases['1.3'] = ['0.2.0', '~1.3.0', '1.3.0', 'minor'];
            $Cases['2.0'] = ['0.3.0', '^2.0', '2.0.0', 'major'];
        }
        $Series = [];
        $Hashes = [];
        $History = [];
        foreach ($Cases as $Key => [$Revision, $Constraint, $Sample, $Value]) {
            $Id = self::PACKAGE . '/' . $Revision;
            if (!is_dir($Directory . '/' . $Id)) { mkdir($Directory . '/' . $Id, 0700, true); }
            $Manifest = ['schema' => 1, 'name' => self::PACKAGE, 'version' => $Revision,
                'requires' => [self::PACKAGE => $Constraint, self::DEPENDENCY => '>=3.1.3 <3.2'],
                'configuration' => [['path' => ['parameters', 'fixture', 'value'], 'value' => $Value]], 'files' => []];
            self::Json($Directory . '/' . $Id . '/manifest.json', $Manifest);
            $Series[$Key] = $Revision;
            $Hashes[$Id] = hash('sha256', json_encode($Manifest, JSON_THROW_ON_ERROR) . '[]');
            $History[$Id] = ['sha256' => $Hashes[$Id], 'versions' => [self::PACKAGE => $Sample, self::DEPENDENCY => '3.1.3']];
        }
        self::Json($Directory . '/composer.json', ['name' => 'ender/recipes-official', 'type' => 'library']);
        self::Json($Directory . '/catalog.json', ['schema' => 1, 'channel' => 'official', 'recipes' => $Hashes, 'series' => [self::PACKAGE => $Series]]);
        return $History;
    }

    private static function Json(string $Path, array $Data): void
    {
        file_put_contents($Path, json_encode($Data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    }
}
