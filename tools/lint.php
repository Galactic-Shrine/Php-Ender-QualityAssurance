<?php
declare(strict_types=1);

$Parent = dirname(__DIR__, 2);
$Inventory = json_decode(file_get_contents($Parent . '/Php-Ender-Workspace/projects.json'), true, flags: JSON_THROW_ON_ERROR);
$Count = $Failed = 0;
foreach (array_merge($Inventory['projects'], $Inventory['support']) as $Project) {
    $Directory = $Parent . '/' . $Project['directory'];
    if (!is_dir($Directory)) { throw new RuntimeException('Missing project: ' . $Directory); }
    $Tree = new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($Directory, FilesystemIterator::SKIP_DOTS),
        static fn (SplFileInfo $File): bool => !$File->isLink() && !in_array($File->getFilename(), ['vendor', 'var', '.git', '.phpunit.cache', 'coverage'], true)
    );
    foreach (new RecursiveIteratorIterator($Tree) as $File) {
        if (!$File->isFile() || (strtolower($File->getExtension()) !== 'php' && !($File->getFilename() === 'console' && basename($File->getPath()) === 'bin'))) { continue; }
        ++$Count;
        $Output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($File->getPathname()) . ' 2>&1', $Output, $Code);
        if ($Code !== 0) { ++$Failed; echo implode("\n", $Output), "\n"; }
    }
}
echo "PHP syntax: {$Count} checked, {$Failed} failures.\n";
exit($Failed === 0 ? 0 : 1);
