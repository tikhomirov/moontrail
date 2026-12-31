<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Provenance\SpentActivityClaims;
use MoonShine\MoonTrail\Versioning\VersionIdentity;
use MoonShine\MoonTrail\Versioning\VersionStore;
use RuntimeException;

/** Inspect the actual storage schema, never assume that the host's default morph key fits this identity. */
final class IdentityStorage
{
    /** @param array<string, string|null> $keys Canonical values; null still requires a nullable identity column. */
    public static function assertCompatible(Model $storage, array $keys): void
    {
        $connection = $storage->getConnection();
        $schema = $connection->getSchemaBuilder();

        if ($schema->hasTable('moontrail_version_store')) {
            $marker = $connection->table('moontrail_version_store')->where('id', 1)->useWritePdo()->first();

            if ($marker === null || (int) $marker->ready !== 1 || (isset($marker->activity_claims_ready) && (! (bool) $marker->activity_claims_ready || ! $schema->hasTable('moontrail_activity_claims'))) || $marker->origin_digest !== VersionStore::origin($connection)) {
                throw new RuntimeException('Audit storage maintenance is in progress.');
            }
            SpentActivityClaims::assertStoreReady($connection, $marker);
        }
        $columns = array_column($schema->getColumns($storage->getTable()), null, 'name');

        foreach ($keys as $column => $key) {
            $definition = $columns[$column] ?? null;

            if ($definition === null || ($key === null ? ! $definition['nullable'] : ! self::supports($definition['type'], $key, $storage->getConnection()->getDriverName()))) {
                throw new RuntimeException('Audit identity storage schema is incompatible.');
            }
        }
        $pk = $columns[$storage->getKeyName()]['type'] ?? null;

        if (! is_string($pk) || ! self::numericStorageType($pk, $storage->getConnection()->getDriverName())) {
            throw new RuntimeException('Audit record primary key must be numeric.');
        }
    }

    public static function knownIdentityStorageType(string $type, string $driver): bool
    {
        return self::numericStorageType($type, $driver) || $type === 'uuid'
            || ($driver === 'sqlite' && $type === 'varchar')
            || preg_match('/^(?:varchar|character varying)\(([0-9]+)\)$/D', $type, $parts) === 1 && (int) $parts[1] >= 19
            || preg_match('/^(?:char|character)\((26|36)\)$/D', $type) === 1;
    }

    public static function numericStorageType(string $type, string $driver): bool
    {
        return in_array($type, ['bigint', 'bigint unsigned'], true)
            || ($driver === 'sqlite' && $type === 'integer');
    }

    private static function supports(string $type, string $key, string $driver): bool
    {
        if (self::numericStorageType($type, $driver)) {
            return VersionIdentity::decimal($key);
        }

        if ($type === 'uuid') {
            return mb_strlen($key) === 36 && str_contains($key, '-');
        }

        if ($driver === 'sqlite' && $type === 'varchar') {
            return true;
        }

        if (preg_match('/^(?:varchar|character varying)\(([0-9]+)\)$/D', $type, $matches) === 1) {
            return (int) $matches[1] >= mb_strlen($key);
        }

        if (preg_match('/^(?:char|character)\(([0-9]+)\)$/D', $type, $matches) === 1) {
            return (int) $matches[1] === mb_strlen($key) && ! VersionIdentity::decimal($key);
        }

        return false;
    }
}
