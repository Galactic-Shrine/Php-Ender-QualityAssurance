<?php

declare(strict_types=1);

$Root = dirname(__DIR__);
$Count = 0;
$Failed = 0;
foreach ([$Root . '/src', $Root . '/tests', $Root . '/tools', $Root . '/examples', $Root . '/projects/OdysseyTE/src', $Root . '/projects/OdysseyTE/tests', $Root . '/projects/OdysseyTEAdmin/src', $Root . '/projects/OdysseyTEAdmin/tests', $Root . '/skeletons/web'] as $Directory) {
    if (!is_dir($Directory)) { continue; }
    $Iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($Directory, FilesystemIterator::SKIP_DOTS));
    foreach ($Iterator as $File) {
        if (!$File->isFile() || strtolower($File->getExtension()) !== 'php' || $File->getRealPath() === __FILE__) { continue; }
        ++$Count;
        $Output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($File->getPathname()) . ' 2>&1', $Output, $Code);
        if ($Code !== 0) { ++$Failed; echo implode("\n", $Output), "\n"; }
    }
}
echo "PHP syntax: {$Count} checked, {$Failed} failures.\n";
exit($Failed === 0 ? 0 : 1);
