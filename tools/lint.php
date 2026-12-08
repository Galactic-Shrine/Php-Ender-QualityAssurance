<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$count = 0;
$failed = false;
$directories = [$root . '/packages', $root . '/tests', $root . '/tools'];
foreach ($directories as $directory) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || strtolower($file->getExtension()) !== 'php' || $file->getRealPath() === __FILE__) {
            continue;
        }
        ++$count;
        $command = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file->getPathname()) . ' 2>&1';
        exec($command, $output, $status);
        if ($status !== 0) {
            $failed = true;
            echo implode("\n", $output), "\n";
        }
        $output = [];
    }
}
echo "Checked {$count} PHP files.\n";
exit($failed ? 1 : 0);
