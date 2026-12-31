<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

/** One catalog for automatic registration, installation and publication. Historical files remain untouched. */
final class MigrationPaths
{
    /** @return list<string> */
    public static function core(): array
    {
        return [
            '2024_01_01_000001_create_model_versions_table.php',
            '2026_12_31_000005_create_version_ledger.php',
            '2026_12_31_000006_create_rollback_consumptions.php',
            // 000007 was an old combined migration that could modify external Spatie storage.
            // 000008 explicitly prepares core only. Already installed/published 000007 is never rewritten or replayed.
            '2026_12_31_000008_widen_version_identity_keys.php',
            '2026_12_31_000011_preserve_spent_activity_claims.php',
        ];
    }

    /** @return list<string> */
    public static function native(): array
    {
        return [
            '2024_01_01_000002_create_moontrail_activity_log_table.php',
            '2026_03_22_000003_align_moontrail_activity_log_schema.php',
            '2026_03_22_000004_optimize_moontrail_activity_log_indexes.php',
            '2026_12_31_000009_widen_native_activity_identity_keys.php',
            '2026_12_31_000010_prepare_native_activity_provenance.php',
        ];
    }

    public static function path(string $name): string
    {
        return __DIR__ . '/../../database/migrations/' . $name;
    }

    /** @param list<string> $names
     * @return array<string,string>
     */
    public static function publishMap(array $names): array
    {
        $map = [];

        foreach ($names as $name) {
            $map[self::path($name)] = database_path('migrations/' . $name);
        }

        return $map;
    }
}
