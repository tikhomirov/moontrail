<?php

declare(strict_types=1);

$stage = $argv[1] ?? '';

if (! in_array($stage, ['old', 'interrupted', 'stale', 'latest'], true)) {
    throw new RuntimeException('Unexpected fixture backup stage.');
}
$db = new PDO('sqlite:/work/app/database/upgrade.sqlite');
$file = '/work/' . $stage . '-backup.sqlite';

if (file_exists($file)) {
    throw new RuntimeException('Refusing overwrite of backup.');
}
$db->exec('VACUUM INTO ' . $db->quote($file));
