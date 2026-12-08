<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$maps = [
    'GalacticShrine\\Ender\\TextManager\\' => $root . '/packages/text-manager/src/',
    'GalacticShrine\\Ender\\ExceptionBundle\\' => $root . '/packages/exception-bundle/src/',
    'GalacticShrine\\Ender\\Config\\' => $root . '/packages/config/src/',
    'Ender\\TextManager\\' => $root . '/packages/text-manager/src/Legacy/',
];
spl_autoload_register(static function (string $class) use ($maps): void {
    foreach ($maps as $prefix => $directory) {
        if (str_starts_with($class, $prefix)) {
            $file = $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});
