<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Versioning;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Str;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Provenance\ActivityProvenance;
use MoonShine\MoonTrail\Provenance\SpentActivityClaims;
use RuntimeException;
use Throwable;

/** Frozen additive upgrade. Persist expected post-DDL hashes before changing anything, never infer them on resume. */
final class IdentityWidening
{
    /** @var array<string,array<string,bool>> Nullability of owned identity columns. */
    private const COLUMNS = [
        'model_versions'         => ['versionable_id' => false, 'author_id' => true],
        'moontrail_activity_log' => ['subject_id' => true, 'model_id' => false, 'causer_id' => true],
    ];

    public function migrate(Connection $connection, bool $native = false): void
    {
        $scope = $native ? 'native' : 'core';
        $table = $native ? 'moontrail_activity_log' : 'model_versions';
        $schema = $connection->getSchemaBuilder();

        if ($native && ! $schema->hasTable($table)) {
            return; // A late backend preparation runs this same idempotent native step.
        }
        $this->ensureStateTables($connection);
        $state = $connection->table('moontrail_identity_upgrades')->where('scope', $scope)->useWritePdo()->first();
        $store = $connection->table('moontrail_version_store')->where('id', 1)->useWritePdo()->first();

        if ($store === null || $store->origin_digest !== VersionStore::origin($connection) || ! is_string($store->store_uuid)) {
            throw new RuntimeException('Identity upgrade version store origin mismatch.');
        }

        if ($state === null) {
            $this->prepare($connection, $scope, $table, $native);
            $state = $connection->table('moontrail_identity_upgrades')->where('scope', $scope)->useWritePdo()->first();
            $store = $connection->table('moontrail_version_store')->where('id', 1)->useWritePdo()->first();
        }

        if ($state === null || $store === null || $state->store_uuid !== $store->store_uuid || $state->origin_digest !== $store->origin_digest) {
            throw new RuntimeException('Identity upgrade maintenance marker mismatch.');
        }

        if ($state->phase === 'complete') {
            $this->assertWidened($connection, $table);

            return; // Never regenerate attestations or turn a completed migration into a new proof source.
        }

        if ($state->phase !== 'prepared' || (int) $store->ready !== 0 || $state->prior_epoch !== $store->epoch) {
            throw new RuntimeException('Identity upgrade requires frozen prepared state.');
        }
        $columns = array_column($schema->getColumns($table), null, 'name');
        $changes = [];

        foreach (self::COLUMNS[$table] as $name => $nullable) {
            if (! isset($columns[$name])) {
                throw new RuntimeException('Owned identity column is unavailable.');
            }

            if (! $this->wideColumn($columns[$name], $nullable)) {
                $changes[$name] = $nullable;
            }
        }

        if ($changes !== []) {
            $schema->table($table, static function (Blueprint $blueprint) use ($changes): void {
                foreach ($changes as $name => $nullable) {
                    $blueprint->string($name, 64)->nullable($nullable)->change();
                }
            });
        }
        $this->assertWidened($connection, $table);

        // Only final exact post-DDL row and index verification can reactivate the store.
        $connection->transaction(function () use ($connection, $scope, $table, $state): void {
            $store = $connection->table('moontrail_version_store')->where('id', 1)->lockForUpdate()->first();

            if ($store === null || (int) $store->ready !== 0 || $store->store_uuid !== $state->store_uuid
                || $store->origin_digest !== $state->origin_digest || $store->epoch !== $state->prior_epoch
                || $this->tableDigest($connection, $table, false) !== $state->row_digest
                || $this->indexDigest($connection, $table) !== $state->index_digest
                || $this->ledgerDigest($connection) !== $state->ledger_digest) {
                throw new RuntimeException('Identity upgrade verification failed; restore the frozen verified backup.');
            }

            $connection->table('moontrail_identity_upgrades')->where('scope', $scope)->update(['phase' => 'complete']);
            $connection->table('moontrail_version_store')->where('id', 1)->update(['epoch' => (string) Str::uuid(), 'ready' => true]);
        });
    }

    private function prepare(Connection $connection, string $scope, string $table, bool $native): void
    {
        // Atomic prepare: freeze package readers/writers and durably record exact expected data before DDL.
        $connection->transaction(function () use ($connection, $scope, $table, $native): void {
            if ($connection->getDriverName() === 'sqlite') {
                $connection->table('moontrail_version_store')->where('id', 1)->update(['ready' => $connection->raw('ready')]);
            }
            $store = $connection->table('moontrail_version_store')->where('id', 1)->lockForUpdate()->first();

            if ($store === null || (int) $store->ready !== 1 || $store->origin_digest !== VersionStore::origin($connection)
                || $connection->table('moontrail_identity_upgrades')->where('scope', $scope)->exists()) {
                throw new RuntimeException('Identity upgrade requires a ready frozen store.');
            }
            $connection->table('moontrail_version_store')->where('id', 1)->update(['ready' => false]);
            $connection->table('moontrail_identity_upgrades')->insert([
                'scope'        => $scope, 'store_uuid' => $store->store_uuid, 'origin_digest' => $store->origin_digest, 'prior_epoch' => $store->epoch,
                'phase'        => 'prepared', 'row_digest' => $this->tableDigest($connection, $table, true),
                'index_digest' => $this->indexDigest($connection, $table), 'ledger_digest' => $this->ledgerDigest($connection),
            ]);

            if ($native) {
                $this->attestNative($connection, $store->store_uuid);
            }
        });
    }

    private function ensureStateTables(Connection $connection): void
    {
        $schema = $connection->getSchemaBuilder();

        if (! $schema->hasTable('moontrail_identity_upgrades')) {
            $schema->create('moontrail_identity_upgrades', static function (Blueprint $table): void {
                $table->string('scope', 16)->primary();
                $table->string('store_uuid', 36);
                $table->string('origin_digest', 64);
                $table->string('prior_epoch', 36);
                $table->string('phase', 16);
                $table->string('row_digest', 64);
                $table->string('index_digest', 64);
                $table->string('ledger_digest', 64);
            });
        }

        if (! $schema->hasTable('moontrail_activity_codec_attestations')) {
            $schema->create('moontrail_activity_codec_attestations', static function (Blueprint $table): void {
                $table->string('correlation', 64)->primary();
                $table->unsignedBigInteger('activity_id');
                $table->string('binding', 64);
                $table->string('store_uuid', 36);
                $table->string('origin', 64);
                $table->string('old_digest', 64);
                $table->string('new_digest', 64);
            });
        }
    }

    private function attestNative(Connection $connection, string $uuid): void
    {
        $schema = $connection->getSchemaBuilder();

        if (! $schema->hasColumns('moontrail_activity_log', ['moontrail_correlation', 'moontrail_version_binding'])) {
            return; // No old proof could have been established. Never infer one.
        }
        $versions = (new ModelVersion)->setConnection($connection->getName());
        $activities = (new MoonTrailActivity)->setConnection($connection->getName());
        $proof = new ActivityProvenance;

        foreach ($versions->newQueryWithoutScopes()->withoutEagerLoads()->useWritePdo()->whereNotNull('activity_provenance')->whereNotNull('activity_id')->lazyById(100) as $version) {
            try {
                $metadata = $version->getAttribute('activity_provenance');

                if (! is_array($metadata) || ($metadata['driver'] ?? null) !== 'database') {
                    continue;
                }
                $activity = $activities->newQueryWithoutScopes()->withoutEagerLoads()->useWritePdo()->find($version->activity_id);

                if (! $activity instanceof MoonTrailActivity) {
                    continue;
                }
                $attestation = $proof->legacyNativeAttestation($version, $activity, $uuid);
            } catch (QueryException $error) {
                throw $error;
            } catch (Throwable) {
                // Incompatible/altered legacy proof is deliberately not attested.
                continue;
            }

            if ($attestation !== null) {
                $connection->table('moontrail_activity_codec_attestations')->insert($attestation);
            }
        }
    }

    private function tableDigest(Connection $connection, string $table, bool $predict): string
    {
        $hash = hash_init('sha256');

        foreach ($connection->table($table)->useWritePdo()->lazyById(200) as $row) {
            $raw = (array) $row;

            if ($predict) {
                foreach (self::COLUMNS[$table] as $column => $nullable) {
                    $value = $raw[$column] ?? null;

                    if ($value === null && $nullable) {
                        continue;
                    }

                    if ((! is_string($value) && ! is_int($value)) || mb_strlen((string) $value) > 64) {
                        throw new RuntimeException('Owned identity cannot be widened without changing stored data.');
                    }
                    $raw[$column] = (string) $value;
                }
            }
            ksort($raw);
            hash_update($hash, serialize($raw));
        }

        return hash_final($hash);
    }

    private function ledgerDigest(Connection $connection): string
    {
        $hash = hash_init('sha256');

        foreach ($connection->table('moontrail_version_ledger')->useWritePdo()->lazyById(200, 'identity_digest') as $row) {
            $raw = (array) $row;
            ksort($raw);
            hash_update($hash, serialize($raw));
        }

        if ($connection->getSchemaBuilder()->hasTable('moontrail_activity_claims')) {
            hash_update($hash, (new SpentActivityClaims)->manifestDigest($connection));
        }

        return hash_final($hash);
    }

    private function indexDigest(Connection $connection, string $table): string
    {
        $indexes = [];

        foreach ($connection->getSchemaBuilder()->getIndexes($table) as $index) {
            $indexes[$index['name']] = [$index['columns'], $index['unique'], $index['primary']];
        }
        ksort($indexes);

        return hash('sha256', serialize($indexes));
    }

    /** @param array<string,mixed> $column */
    private function wideColumn(array $column, bool $nullable): bool
    {
        return in_array($column['type'], ['varchar(64)', 'character varying(64)', 'varchar'], true) && $column['nullable'] === $nullable;
    }

    private function assertWidened(Connection $connection, string $table): void
    {
        $columns = array_column($connection->getSchemaBuilder()->getColumns($table), null, 'name');

        foreach (self::COLUMNS[$table] as $name => $nullable) {
            if (! isset($columns[$name]) || ! $this->wideColumn($columns[$name], $nullable)) {
                throw new RuntimeException('Owned identity widening is incomplete.');
            }
        }
    }
}
