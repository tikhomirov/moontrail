<?php

declare(strict_types=1);
use App\Models\UpgradeSubject;

// Add forward-compatible owner attestations before the old package runs,
// preserving the actual old published configuration bytes across upgrade.
$path = 'config/moontrail.php';
$config = file_get_contents($path);
$config = str_replace('return [', 'return [' . PHP_EOL . "    'authorization' => ['isolated_connection' => '" . $argv[1] . ('\', \'subject_classes\' => [\\' . UpgradeSubject::class . '::class]],'), $config);
$config = str_replace("'versioning' => [", "'versioning' => [" . PHP_EOL . ('        \'legacy_subjects\' => [\'upgrade-subject\' => [\'class\' => \\' . UpgradeSubject::class . '::class, \'table\' => \'upgrade_subjects\']],'), $config);

if (! str_contains($config, 'legacy_subjects')) {
    throw new RuntimeException('Owner mapping not configured.');
}

// One real host deliberately retained an older published headless config
// shape without ui_adapter; both releases must preserve that host decision.
if ($argv[1] === 'sqlite' && $argv[2] === 'database') {
    $config = str_replace("    'ui_adapter' => 'headless'," . PHP_EOL, '', $config);

    if (str_contains($config, "'ui_adapter' =>")) {
        throw new RuntimeException('Legacy config fixture did not omit adapter.');
    }
}
file_put_contents($path, $config);
