<?php

declare(strict_types=1);

$Root = dirname(__DIR__);
if (is_file($Root . '/vendor/autoload.php')) {
    require_once $Root . '/vendor/autoload.php';
}

// Local monorepo autoload also works before path repositories are installed.
$Maps = [];
foreach (glob($Root . '/src/GalacticShrine/Ender/*/*/composer.json') ?: [] as $ManifestFile) {
    $Manifest = json_decode(file_get_contents($ManifestFile), true, flags: JSON_THROW_ON_ERROR);
    foreach (($Manifest['autoload']['psr-4'] ?? []) as $Prefix => $Directory) {
        $Maps[$Prefix] = dirname($ManifestFile) . '/' . $Directory;
    }
}
uksort($Maps, static fn (string $A, string $B): int => strlen($B) <=> strlen($A));
spl_autoload_register(static function (string $Class) use ($Maps): void {
    foreach ($Maps as $Prefix => $Directory) {
        if (!str_starts_with($Class, $Prefix)) {
            continue;
        }
        $File = $Directory . str_replace('\\', '/', substr($Class, strlen($Prefix))) . '.php';
        if (is_file($File)) {
            require $File;
        }
        return;
    }
});
require_once __DIR__ . '/Support/Assertions.php';
require_once __DIR__ . '/Support/Fixtures.php';
require_once __DIR__ . '/Support/ExampleOrderMessage.php';

require_once __DIR__ . '/Support/FakeRedisClient.php';

// Standalone Odyssey project is developed in the workspace, not in Ender's src/.
spl_autoload_register(static function (string $Class) use ($Root): void {
    $Prefix = 'GalacticShrine\\Odyssey\\';
    if (!str_starts_with($Class, $Prefix)) { return; }
    $File = $Root . '/projects/OdysseyTE/src/' . str_replace('\\', '/', substr($Class, strlen($Prefix))) . '.php';
    if (is_file($File)) { require $File; }
});

// Optional Odyssey administration is not installed with Ender webapp by default.
spl_autoload_register(static function (string $Class) use ($Root): void {
    $Prefix = 'GalacticShrine\\Odyssey\\Admin\\';
    if (!str_starts_with($Class, $Prefix)) { return; }
    $File = $Root . '/projects/OdysseyTEAdmin/src/' . str_replace('\\', '/', substr($Class, strlen($Prefix))) . '.php';
    if (is_file($File)) { require $File; }
});
