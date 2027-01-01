<?php

declare(strict_types=1);

// A narrow EOL compatibility lane only. Do not ignore unrelated advisories,
// abandoned dependencies, malformed reports, or Composer/network failures.
$report = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);

if (! array_key_exists('advisories', $report) || ! array_key_exists('abandoned', $report)
    || ! is_array($report['advisories']) || ! is_array($report['abandoned']) || $report['abandoned'] !== []) {
    throw new RuntimeException('Malformed or abandoned-package legacy audit.');
}

foreach ($report['advisories'] as $package => $advisories) {
    if ($package !== 'laravel/framework' || ! is_array($advisories)) {
        throw new RuntimeException('Unrelated package advisory in legacy Laravel 11 lane.');
    }
}
$count = count($report['advisories']['laravel/framework'] ?? []);
$exit = (int) ($argv[2] ?? -1);

if (! in_array($exit, [0, 1], true) || ($exit === 1) !== ($count > 0)) {
    throw new RuntimeException('Legacy Composer audit exit status does not match allowed advisory evidence.');
}
printf("PASS legacy-only audit: %d Laravel framework advisories; no unrelated/abandoned packages\n", $count);
