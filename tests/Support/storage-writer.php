<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

use GalacticShrine\Ender\Storage\Exception\StorageConflictException;
use GalacticShrine\Ender\Storage\JsonStore;
use GalacticShrine\Ender\Storage\YamlStore;

[$Script, $Format, $Directory, $Id] = $argv;
$Store = $Format === 'json' ? new JsonStore($Directory) : new YamlStore($Directory);
$Snapshot = $Store->Load('race');
file_put_contents($Directory . '/' . $Id . '.ready', 'ready');
$Deadline = microtime(true) + 15;
while (!is_file($Directory . '/go')) {
    if (microtime(true) > $Deadline) { throw new RuntimeException('Race barrier timeout.'); }
    usleep(10000);
    clearstatcache();
}
try { $Store->Save('race', $Snapshot['revision'], ['writer' => $Id]); echo 'saved'; }
catch (StorageConflictException) { echo 'conflict'; }