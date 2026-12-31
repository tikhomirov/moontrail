<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Versioning;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use RuntimeException;

/** Maintenance-only resumable legacy adoption. Unattested identities remain quarantined. */
final class VersionLedgerMigrator
{
    public function backfill(Connection $connection): void
    {
        $store = $connection->table('moontrail_version_store')->where('id', 1)->first();

        if ($store === null || $store->origin_digest !== VersionStore::origin($connection)) {
            throw new RuntimeException('Version store origin mismatch.');
        }

        $connection->table('moontrail_version_store')->where('id', 1)->update(['ready' => false]);
        $connection->transaction(function () use ($connection, $store): void {
            $groups = [];

            foreach ($connection->table('model_versions')->orderBy('id')->cursor() as $row) {
                $type = $row->versionable_type;

                $key = VersionIdentity::canonicalKey($row->versionable_id);

                if (! is_string($type) || $type === '' || ! is_numeric($row->version) || (int) $row->version < 1 || (int) $row->version > VersionStore::MAX_VERSION) {
                    throw new RuntimeException('Malformed legacy version identity; maintenance required.');
                }
                $digest = VersionIdentity::digest((string) $store->store_uuid, $type, $key);
                $groups[$digest] ??= ['type' => $type, 'key' => $key, 'high' => 0, 'versions' => []];

                if (isset($groups[$digest]['versions'][(int) $row->version])) {
                    throw new RuntimeException('Duplicate legacy version identity; maintenance required.');
                }
                $groups[$digest]['versions'][(int) $row->version] = (int) $row->id;
                $groups[$digest]['high'] = max($groups[$digest]['high'], (int) $row->version);
            }

            // The owner supplies a trusted stable class/table mapping when legacy rows can be adopted.
            // No arbitrary class from stored rows is instantiated by migration.
            $mapping = config('moontrail.versioning.legacy_subjects', []);

            foreach ($groups as $digest => $group) {
                $entry = is_array($mapping) ? ($mapping[$group['type']] ?? null) : null;
                $valid = is_array($entry) && is_string($entry['class'] ?? null) && is_string($entry['table'] ?? null)
                    && $entry['class'] !== '' && $entry['table'] !== '';
                $existing = $connection->table('moontrail_version_ledger')->where('identity_digest', $digest)->first();

                if ($existing !== null && ($existing->subject_type !== $group['type'] || $existing->subject_key !== $group['key'])) {
                    throw new RuntimeException('Legacy identity digest collision.');
                }

                if ($existing !== null && is_string($existing->subject_class) && is_string($existing->subject_table)) {
                    $entry = ['class' => $existing->subject_class, 'table' => $existing->subject_table];
                    $valid = true;
                }
                $generation = $existing->generation ?? (string) Str::uuid();
                $connection->table('moontrail_version_ledger')->updateOrInsert(['identity_digest' => $digest], [
                    'subject_type'  => $group['type'], 'subject_key' => $group['key'],
                    'subject_class' => $valid ? $entry['class'] : null, 'subject_table' => $valid ? $entry['table'] : null,
                    'generation'    => $generation, 'high_water' => max($group['high'], (int) ($existing->high_water ?? 0)),
                    'retired'       => ! $valid || (bool) ($existing->retired ?? false),
                ]);

                foreach ($group['versions'] as $rowId) {
                    $connection->table('model_versions')->where('id', $rowId)->update(['identity_digest' => $digest, 'identity_generation' => $generation]);
                }
            }
            $canonical = [];

            foreach ($connection->table('moontrail_version_ledger')->whereNotNull('subject_class')->cursor() as $row) {
                $key = serialize([$row->subject_class, $row->subject_key]);
                $canonical[$key][] = $row->identity_digest;
            }

            foreach ($canonical as $digests) {
                if (count($digests) > 1) {
                    $connection->table('moontrail_version_ledger')->whereIn('identity_digest', $digests)->update(['retired' => true]);
                }
            }
        });
    }
}
