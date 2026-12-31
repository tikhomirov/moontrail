<?php

declare(strict_types=1);

function upgradeAssert(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function exactPackage(string $directory, string $version): array
{
    $manifest = json_decode(file_get_contents($directory . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    $sha = $manifest['source_sha'];
    $archive = $directory . '/' . $manifest['archive'];
    upgradeAssert(preg_match('/^[0-9a-f]{40}$/D', $sha) === 1 && $manifest['archive'] === "moontrail-{$sha}.zip"
        && hash_file('sha256', $archive) === $manifest['dist_sha256'] && sha1_file($archive) === $manifest['dist_sha1'], 'Dist identity mismatch.');
    $source = shell_exec('unzip -p ' . escapeshellarg($archive) . ' ' . escapeshellarg("moontrail-{$sha}/composer.json"));
    upgradeAssert(is_string($source) && hash('sha256', $source) === $manifest['files']['composer.json']['sha256'], 'Dist metadata mismatch.');
    $package = json_decode($source, true, flags: JSON_THROW_ON_ERROR);
    upgradeAssert($package['name'] === 'tikhomirov/moontrail', 'Unexpected package.');
    $package['version'] = $version;
    $package['dist'] = ['type' => 'zip', 'url' => 'file://' . $archive, 'reference' => $sha, 'shasum' => $manifest['dist_sha1']];
    unset($package['source']);

    return $package;
}

$action = $argv[1] ?? '';

if ($action === 'configure') {
    $old = exactPackage('/old-dist', '1.3.2');
    $new = exactPackage('/dist', '1.4.0-RC1');
    $root = json_decode(file_get_contents('/work/app/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    upgradeAssert($root['name'] === 'laravel/laravel', 'Unexpected skeleton.');
    $root['require']['laravel/framework'] = $argv[2];
    $root['require']['tikhomirov/moontrail'] = '1.3.2';

    if ($argv[3] === 'spatie') {
        $root['require']['spatie/laravel-activitylog'] = '4.12.3';
    }
    $root['repositories'] = [['type' => 'package', 'canonical' => true, 'package' => [$old, $new]]];
    unset($root['require-dev'], $root['autoload-dev'], $root['scripts']);
    $root['minimum-stability'] = 'stable';
    $root['prefer-stable'] = true;
    $root['config']['allow-plugins'] = false;
    $root['config']['preferred-install'] = 'dist';
    file_put_contents('/work/app/composer.json', json_encode($root, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
} elseif ($action === 'upgrade') {
    $rootFile = $argv[2] . '/composer.json';
    $root = json_decode(file_get_contents($rootFile), true, flags: JSON_THROW_ON_ERROR);
    upgradeAssert($root['require']['tikhomirov/moontrail'] === '1.3.2', 'Expected exact old requirement.');
    $root['require']['tikhomirov/moontrail'] = '1.4.0-RC1';
    file_put_contents($rootFile, json_encode($root, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
} elseif ($action === 'compare-locks') {
    $before = json_decode(file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR);
    $after = json_decode(file_get_contents($argv[3]), true, flags: JSON_THROW_ON_ERROR);
    $old = array_column($before['packages'], null, 'name');
    $new = array_column($after['packages'], null, 'name');
    upgradeAssert($old['tikhomirov/moontrail']['version'] === '1.3.2' && $new['tikhomirov/moontrail']['version'] === '1.4.0-RC1', 'Unexpected MoonTrail lock transition.');
    unset($old['tikhomirov/moontrail'], $new['tikhomirov/moontrail']);
    upgradeAssert($old === $new && $before['packages-dev'] === [] && $after['packages-dev'] === [], 'Unexpected non-MoonTrail dependency drift.');
    echo "PASS exact dependency lock: only MoonTrail changed\n";
} else {
    throw new RuntimeException('Unexpected package action.');
}
