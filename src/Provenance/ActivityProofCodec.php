<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Provenance;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Versioning\VersionStore;

/** Immutable V1 raw fingerprints and explicitly versioned post-upgrade fingerprints. */
final class ActivityProofCodec
{
    public const RAW_V2 = 'raw-v2';

    /** @param array<string,mixed> $raw */
    public static function digest(array $raw): string
    {
        unset($raw['moontrail_version_binding']);
        ksort($raw);

        return hash('sha256', serialize($raw));
    }

    /** @param array<string,mixed> $metadata */
    public static function matches(Model $activity, array $metadata): bool
    {
        $connection = $activity->getConnection();

        return self::matchesFrozen($activity, $metadata, (new VersionStore)->uuid($connection, current: $connection->transactionLevel() > 0));
    }

    /** Frozen receipt migration may use the already lock-verified store UUID before readiness is enabled.
     * @param array<string,mixed> $metadata
     */
    public static function matchesFrozen(Model $activity, array $metadata, string $uuid): bool
    {
        $raw = $activity->getRawOriginal();
        $digest = self::digest($raw);
        $oldDigest = $metadata['row_digest'] ?? null;

        if (! is_string($oldDigest)) {
            return false;
        }
        $codec = $metadata['codec'] ?? null;

        if ($codec === self::RAW_V2) {
            return hash_equals($oldDigest, $digest);
        }

        if ($codec !== null) {
            return false;
        }

        // Old external Spatie schemas were never altered by the native widening.
        // Old native proof must have explicit preflight attestation after migration.
        $connection = $activity->getConnection();

        if (! $activity instanceof MoonTrailActivity || ! $connection->getSchemaBuilder()->hasTable('moontrail_identity_upgrades')) {
            return hash_equals($oldDigest, $digest);
        }
        $state = $connection->table('moontrail_identity_upgrades')->where('scope', 'native')->useWritePdo()->first();

        if ($state === null) {
            return hash_equals($oldDigest, $digest);
        }

        if ($state->scope !== 'native' || $state->phase !== 'complete' || $state->store_uuid !== $uuid || $state->origin_digest !== VersionStore::origin($connection)) {
            return false;
        }
        $binding = $metadata['binding'] ?? null;
        $correlation = $metadata['correlation'] ?? null;
        $activityId = $activity->getKey();

        if (! is_int($activityId) || ! is_string($binding) || ! is_string($correlation) || $raw['moontrail_version_binding'] !== $binding
            || ! $connection->getSchemaBuilder()->hasTable('moontrail_activity_codec_attestations')) {
            return false;
        }
        $proof = $connection->table('moontrail_activity_codec_attestations')->useWritePdo()->where('correlation', $correlation)->first();

        return $proof !== null && $proof->correlation === $correlation
            && $proof->store_uuid === $uuid
            && $proof->origin === ($metadata['origin'] ?? null)
            && (string) $proof->activity_id === (string) $activityId
            && $proof->binding === $binding && $proof->old_digest === $oldDigest
            && is_string($proof->new_digest) && hash_equals($proof->new_digest, $digest);
    }

    public static function completed(Connection $connection, string $scope): bool
    {
        if (! $connection->getSchemaBuilder()->hasTable('moontrail_identity_upgrades')) {
            return false;
        }
        $row = $connection->table('moontrail_identity_upgrades')->useWritePdo()->where('scope', $scope)->first();

        return $row !== null && $row->scope === $scope && $row->phase === 'complete'
            && $row->origin_digest === VersionStore::origin($connection)
            && $row->store_uuid === (new VersionStore)->uuid($connection, current: $connection->transactionLevel() > 0);
    }
}
