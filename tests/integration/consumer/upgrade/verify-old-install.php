<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use MoonShine\MoonTrail\MoonTrailServiceProvider;

function checkDist(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$manifest = json_decode(file_get_contents('/old-dist/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
$archive = '/old-dist/' . $manifest['archive'];
$expected = ['type' => 'zip', 'url' => 'file://' . $archive, 'reference' => $manifest['source_sha'], 'shasum' => $manifest['dist_sha1']];
checkDist(hash_file('sha256', $archive) === $manifest['dist_sha256'] && sha1_file($archive) === $manifest['dist_sha1'], 'Dist byte hash mismatch.');
$lock = json_decode(file_get_contents('/work/app/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
$installed = json_decode(file_get_contents('/work/app/vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);

foreach (['lock' => $lock['packages'], 'installed' => $installed['packages']] as $kind => $packages) {
    $matching = array_values(array_filter($packages, static fn (array $package): bool => $package['name'] === 'tikhomirov/moontrail'));
    checkDist(count($matching) === 1, 'Expected exactly one MoonTrail entry in ' . $kind);
    $record = $matching[0];
    $actualDist = $record['dist'];
    ksort($actualDist);
    ksort($expected);
    checkDist($actualDist === $expected && ! isset($record['source']) && $record['version'] === '1.3.2', 'Exact immutable dist mismatch in ' . $kind);

    if ($kind === 'installed') {
        checkDist(($record['installation-source'] ?? null) === 'dist', 'Package not installed from dist.');
    }
}
checkDist($lock['packages-dev'] === [], 'Unexpected locked dev dependencies.');
checkDist(($installed['dev'] ?? null) === false, 'Composer install is not no-dev.');
$directory = '/work/app/vendor/tikhomirov/moontrail';
checkDist(realpath($directory) === $directory && ! is_link($directory), 'Distribution path must be a physical vendor directory.');
$files = [];

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $file) {
    checkDist(! $file->isLink(), 'Unexpected symlink in installed distribution.');

    if ($file->isDir()) {
        continue;
    }
    checkDist($file->isFile(), 'Unexpected nonregular installed distribution entry.');
    $relative = mb_substr($file->getPathname(), mb_strlen($directory) + 1);
    $files[$relative] = ['bytes' => $file->getSize(), 'sha256' => hash_file('sha256', $file->getPathname())];
}
ksort($files);
checkDist($files === $manifest['files'], 'Installed file list/hash differs from exact extracted Git manifest.');

require '/work/app/vendor/autoload.php';

$lane = is_file('/lane.json') ? json_decode(file_get_contents('/lane.json'), true, flags: JSON_THROW_ON_ERROR) : null;
$expectedOptional = [
    'moonshine/moonshine'        => ($lane['adapter'] ?? null) === 'moonshine' ? $lane['adapter_version'] : null,
    'livewire/livewire'          => ($lane['adapter'] ?? null) === 'livewire' ? $lane['adapter_version'] : null,
    'spatie/laravel-activitylog' => $lane['spatie_version'] ?? null,
    'orchestra/testbench'        => null,
    'pestphp/pest'               => null,
];

foreach ($expectedOptional as $optional => $expectedVersion) {
    checkDist($expectedVersion === null ? ! InstalledVersions::isInstalled($optional) : InstalledVersions::isInstalled($optional)
        && mb_ltrim((string) InstalledVersions::getPrettyVersion($optional), 'v') === mb_ltrim($expectedVersion, 'v'), 'Unexpected optional/dev package version: ' . $optional);
}

if ($lane !== null) {
    checkDist($lane['php'] === PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION
        && mb_ltrim((string) InstalledVersions::getPrettyVersion('laravel/framework'), 'v') === mb_ltrim($lane['framework'], 'v'), 'Unexpected actual PHP/framework version.');
}
checkDist(InstalledVersions::getReference('tikhomirov/moontrail') === $manifest['source_sha'], 'Composer runtime reference mismatch.');
checkDist(realpath((string) (new ReflectionClass(MoonTrailServiceProvider::class))->getFileName()) === $directory . '/src/MoonTrailServiceProvider.php', 'MoonTrail provider loaded outside exact vendor dist.');
printf("PASS installed immutable dist %s (%d files, lock SHA256=%s)\n", $manifest['source_sha'], count($files), hash_file('sha256', '/work/app/composer.lock'));
file_put_contents('/work/old-dist.passed', 'PASS');
