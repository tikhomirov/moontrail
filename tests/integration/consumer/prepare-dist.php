<?php

declare(strict_types=1);

// Runs before the consumer's autoloader exists. Only the exact local ZIP
// supplies MoonTrail's package metadata and distribution bytes.
$manifest = json_decode(file_get_contents('/dist/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
$sha = $manifest['source_sha'];
$archive = '/dist/' . $manifest['archive'];

if (! preg_match('/^[0-9a-f]{40}$/D', $sha) || $manifest['archive'] !== "moontrail-{$sha}.zip"
    || hash_file('sha256', $archive) !== $manifest['dist_sha256'] || sha1_file($archive) !== $manifest['dist_sha1']) {
    throw new RuntimeException('Candidate archive identity mismatch.');
}
$packageJson = shell_exec('unzip -p ' . escapeshellarg($archive) . ' ' . escapeshellarg("moontrail-{$sha}/composer.json"));

if (! is_string($packageJson) || hash('sha256', $packageJson) !== $manifest['files']['composer.json']['sha256']) {
    throw new RuntimeException('Distribution composer.json mismatch.');
}
$package = json_decode($packageJson, true, flags: JSON_THROW_ON_ERROR);

if ($package['name'] !== 'tikhomirov/moontrail') {
    throw new RuntimeException('Unexpected package.');
}
$package['version'] = '1.4.0-RC1';
$package['dist'] = ['type' => 'zip', 'url' => 'file://' . $archive, 'reference' => $sha, 'shasum' => $manifest['dist_sha1']];
unset($package['source']);
$rootFile = '/work/app/composer.json';
$root = json_decode(file_get_contents($rootFile), true, flags: JSON_THROW_ON_ERROR);

if ($root['name'] !== 'laravel/laravel') {
    throw new RuntimeException('Unexpected official Laravel application skeleton.');
}
$root['require']['tikhomirov/moontrail'] = $package['version'];

if (is_file('/lane.json')) {
    $lane = json_decode(file_get_contents('/lane.json'), true, flags: JSON_THROW_ON_ERROR);

    if ($lane['php'] !== PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION) {
        throw new RuntimeException('Physical PHP version differs from matrix lane.');
    }
    $root['require']['laravel/framework'] = $lane['framework'];

    if ($lane['adapter'] === 'livewire') {
        $root['require']['livewire/livewire'] = $lane['adapter_version'];
    } elseif ($lane['adapter'] === 'moonshine') {
        $root['require']['moonshine/moonshine'] = $lane['adapter_version'];
    }

    if ($lane['spatie_version'] !== null) {
        $root['require']['spatie/laravel-activitylog'] = $lane['spatie_version'];
    }
}
$root['repositories'] = [['type' => 'package', 'canonical' => true, 'package' => $package]];
// The skeleton is authentic, but this consumer intentionally installs no test
// tooling. Discovery is exercised explicitly through the actual Artisan command.
unset($root['require-dev'], $root['autoload-dev'], $root['scripts']);
$root['config']['allow-plugins'] = false;
$root['config']['preferred-install'] = 'dist';
$root['minimum-stability'] = 'stable';
$root['prefer-stable'] = true;
file_put_contents($rootFile, json_encode($root, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
