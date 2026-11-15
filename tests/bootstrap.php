<?php
declare(strict_types=1);

$Root = dirname(__DIR__);
require_once $Root . '/vendor/autoload.php';

/** Explicit inventory: a missing project fails instead of silently skipping architecture checks. */
function EnderPackageManifests(): array
{
    $Inventory = json_decode(file_get_contents(dirname(__DIR__, 2) . '/Php-Ender-Workspace/projects.json'), true, flags: JSON_THROW_ON_ERROR);
    $Files = [];
    foreach ($Inventory['projects'] as $Project) {
        if (!str_starts_with($Project['previous'], 'src/')) { continue; }
        $File = dirname(__DIR__, 2) . '/' . $Project['directory'] . '/composer.json';
        if (!is_file($File)) { throw new RuntimeException('Missing package manifest: ' . $File); }
        $Files[] = $File;
    }
    if ($Files === []) { throw new RuntimeException('The package inventory is empty.'); }
    return $Files;
}

require_once __DIR__ . '/Support/Assertions.php';
require_once __DIR__ . '/Support/Fixtures.php';
require_once __DIR__ . '/Support/ExampleOrderMessage.php';
require_once __DIR__ . '/Support/FakeRedisClient.php';
