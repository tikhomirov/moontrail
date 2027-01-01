<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Provenance;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Str;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Versioning\VersionIdentity;
use MoonShine\MoonTrail\Versioning\VersionStore;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use stdClass;
use Throwable;

/** Durable spent correlation receipts contain no payload and survive activity and version retention. */
final class SpentActivityClaims
{
    private const TABLE = 'moontrail_activity_claims';

    /** A pre-widening V1 store is compatible; a partially applied C1c migration is not. */
    public static function assertStoreReady(Connection $connection, stdClass $marker): void
    {
        $schema = $connection->getSchemaBuilder();

        if (isset($marker->activity_claims_ready)) {
            if (! (bool) $marker->activity_claims_ready || ! $schema->hasTable(self::TABLE)) {
                throw new RuntimeException('Activity claim preservation is incomplete.');
            }

            return;
        }

        if ($schema->hasTable('moontrail_identity_upgrades')
            && $connection->table('moontrail_identity_upgrades')->where('scope', 'core')->where('phase', 'complete')->useWritePdo()->exists()) {
            throw new RuntimeException('Activity claim preservation is incomplete.');
        }
    }

    public function install(Connection $connection): void
    {
        $schema = $connection->getSchemaBuilder();

        if (! $schema->hasColumn('moontrail_version_store', 'activity_claims_ready')) {
            $schema->table('moontrail_version_store', static function (Blueprint $table): void {
                $table->boolean('activity_claims_ready')->default(false);
            });
        }

        if (! $schema->hasTable(self::TABLE)) {
            $marker = $connection->table('moontrail_version_store')->where('id', 1)->useWritePdo()->first();

            if ($marker !== null && (bool) ($marker->activity_claims_ready ?? false)) {
                throw new RuntimeException('An installed spent claim store is missing; restore verified backup.');
            }
            $schema->create(self::TABLE, static function (Blueprint $table): void {
                $table->string('correlation', 64)->primary();
                $table->string('binding', 64);
                $table->string('origin', 64);
                $table->unsignedBigInteger('activity_id');
                $table->boolean('retired')->default(false);
            });
        }
        $this->assertStorage($connection);
        $connection->transaction(function () use ($connection): void {
            if ($connection->getDriverName() === 'sqlite') {
                $connection->table('moontrail_version_store')->where('id', 1)->update(['ready' => $connection->raw('ready')]);
            }
            $marker = $connection->table('moontrail_version_store')->where('id', 1)->lockForUpdate()->first();

            if ($marker === null || (int) $marker->ready !== 1 || ! is_string($marker->store_uuid) || $marker->origin_digest !== VersionStore::origin($connection)) {
                throw new RuntimeException('Activity claim preservation requires the ready frozen version store.');
            }

            if ((bool) $marker->activity_claims_ready) {
                return;
            }
            $models = [new MoonTrailActivity];

            if (class_exists(Activity::class) && config('activitylog.activity_model', Activity::class) === Activity::class) {
                $models[] = new Activity;
            }

            foreach ($models as $model) {
                try {
                    $actual = $model->getConnection();
                } catch (Throwable) {
                    // A missing model connection cannot establish an active historical row.
                    continue;
                }

                if ($actual === $connection) {
                    $this->backfill($model, $marker->store_uuid);
                }
            }
            $this->backfillVersionEvidence($connection, $marker->store_uuid);
            $connection->table('moontrail_version_store')->where('id', 1)->update([
                'activity_claims_ready' => true, 'epoch' => (string) Str::uuid(),
            ]);
        });
    }

    /** Explicit late backend preparation preserves any surviving historic spent claims, not new proof. */
    public function preservePrepared(Model $model): void
    {
        $connection = $model->getConnection();

        if ($connection !== (new ModelVersion)->getConnection() || ! $connection->getSchemaBuilder()->hasTable(self::TABLE)) {
            return;
        }
        $connection->transaction(function () use ($model, $connection): void {
            $this->backfill($model, (new VersionStore)->uuid($connection, current: true), retireMissing: true);
        });
    }

    /** Called under the same exclusive activity/ledger transaction as the first claim. */
    public function record(Model $activity, string $binding, string $origin): void
    {
        $connection = $activity->getConnection();

        if (! $this->installedOrLegacy($connection)) {
            return;
        }
        $uuid = (new VersionStore)->uuid($connection, current: true);
        $receipt = $this->receipt($activity, $binding, $uuid);

        if ($connection->transactionLevel() < 1 || $receipt['origin'] !== $origin
            || $connection->table(self::TABLE)->insertOrIgnore($receipt + ['retired' => false]) !== 1) {
            throw new RuntimeException('Owned activity correlation has already been spent or is unavailable.');
        }
        $stored = $connection->table(self::TABLE)->where('correlation', $receipt['correlation'])->lockForUpdate()->first();

        if ($stored === null || ! $this->same($stored, $receipt) || (bool) $stored->retired) {
            throw new RuntimeException('Owned activity spent receipt did not roundtrip exactly.');
        }
    }

    /** @param array<string,mixed> $metadata */
    public function active(Model $activity, array $metadata): bool
    {
        $connection = $activity->getConnection();

        if (! $this->installedOrLegacy($connection)) {
            return true;
        }
        $binding = $metadata['binding'] ?? null;

        if (! is_string($binding)) {
            return false;
        }
        $receipt = $this->receipt($activity, $binding, (new VersionStore)->uuid($connection, current: $connection->transactionLevel() > 0));
        $query = $connection->table(self::TABLE)->where('correlation', $receipt['correlation'])->useWritePdo();
        $stored = ($connection->transactionLevel() > 0 ? $query->sharedLock() : $query)->first();

        return $stored !== null && $this->same($stored, $receipt) && ! (bool) $stored->retired && $receipt['origin'] === ($metadata['origin'] ?? null);
    }

    /** Called from package activity retention before deleting the payload, in the same transaction. */
    public function retire(Model $activity): void
    {
        $binding = $activity->getRawOriginal('moontrail_version_binding');

        if ($binding === null) {
            return;
        }
        $connection = $activity->getConnection();

        if (! is_string($binding) || $connection !== (new ModelVersion)->getConnection()
            || $connection->transactionLevel() < 1 || ! $this->installedOrLegacy($connection)) {
            throw new RuntimeException('Claimed activity cannot be pruned without its durable owned receipt.');
        }
        $uuid = (new VersionStore)->uuid($connection, current: true);
        $receipt = $this->receipt($activity, $binding, $uuid);
        $this->preserve($connection, $receipt);
        $connection->table(self::TABLE)->where('correlation', $receipt['correlation'])->update(['retired' => true]);
    }

    /** A latest backup manifest must attest spent receipts, even if the version ledger did not change. */
    public function manifestDigest(Connection $connection, bool $current = false): string
    {
        $this->assertStorage($connection);
        $query = $connection->table(self::TABLE)->useWritePdo()->orderBy('correlation');

        if ($current) {
            $query->lockForUpdate();
        }
        $hash = hash_init('sha256');

        foreach ($query->cursor() as $row) {
            hash_update($hash, serialize([$row->correlation, $row->binding, $row->origin, (string) $row->activity_id, (bool) $row->retired]));
        }

        return hash_final($hash);
    }

    private function backfillVersionEvidence(Connection $connection, string $uuid): void
    {
        $versions = (new ModelVersion)->setConnection($connection->getName());
        $proof = new ActivityProvenance;
        $query = $versions->newQueryWithoutScopes()->withoutEagerLoads()->useWritePdo()->whereNotNull('activity_provenance')->whereNotNull('activity_id')
            ->select(['id', 'versionable_type', 'versionable_id', 'version', 'event', 'activity_id', 'activity_provenance', 'activity_correlation', 'identity_digest', 'identity_generation']);

        foreach ($query->lazyById(200) as $version) {
            $receipt = $proof->historicReceipt($version, $uuid);

            if ($receipt === null) {
                continue;
            }
            $retired = ! $proof->historicRowMatches($version, $uuid);
            $this->preserve($connection, $receipt, $retired);

            if ($retired) {
                $connection->table(self::TABLE)->where('correlation', $receipt['correlation'])->update(['retired' => true]);
            }
        }
    }

    private function backfill(Model $model, string $uuid, bool $retireMissing = false): void
    {
        $connection = $model->getConnection();
        $schema = $connection->getSchemaBuilder();

        if (! $schema->hasTable($model->getTable()) || ! $schema->hasColumn($model->getTable(), 'moontrail_version_binding')) {
            return;
        }
        $query = $model->newQueryWithoutScopes()->withoutEagerLoads()->useWritePdo()->whereNotNull('moontrail_version_binding')->lockForUpdate();

        if (! $schema->hasColumn($model->getTable(), 'moontrail_correlation')) {
            if ($query->exists()) {
                throw new RuntimeException('Historic spent activity correlation is unavailable.');
            }

            return;
        }

        foreach ($query->select(['id', 'moontrail_correlation', 'moontrail_version_binding'])->lazyById(200) as $activity) {
            $binding = $activity->getRawOriginal('moontrail_version_binding');

            if (! is_string($binding)) {
                throw new RuntimeException('Historic spent activity binding is unavailable.');
            }
            $this->preserve($connection, $this->receipt($activity, $binding, $uuid), $retireMissing);
        }
    }

    /** @return array{correlation:string,binding:string,origin:string,activity_id:int} */
    private function receipt(Model $activity, string $binding, string $uuid): array
    {
        $correlation = $activity->getRawOriginal('moontrail_correlation');
        $id = $activity->getKey();
        $connection = $activity->getConnection();

        if (! is_string($correlation) || preg_match('/^[0-9a-f]{64}$/D', $correlation) !== 1
            || preg_match('/^[0-9a-f]{64}$/D', $binding) !== 1 || ! is_int($id) || $id < 1 || VersionIdentity::modelKey($activity) !== (string) $id) {
            throw new RuntimeException('Activity claim identity is unavailable.');
        }

        return ['correlation' => $correlation, 'binding' => $binding, 'activity_id' => $id,
            'origin'          => hash('sha256', serialize([$uuid, VersionStore::origin($connection), $connection->getName(), $activity::class, $activity->getTable()]))];
    }

    /** @param array{correlation:string,binding:string,origin:string,activity_id:int} $receipt */
    private function preserve(Connection $connection, array $receipt, bool $retireMissing = false): void
    {
        $connection->table(self::TABLE)->insertOrIgnore($receipt + ['retired' => $retireMissing]);
        $stored = $connection->table(self::TABLE)->where('correlation', $receipt['correlation'])->lockForUpdate()->first();

        if ($stored === null || ! $this->same($stored, $receipt)) {
            throw new RuntimeException('Conflicting spent activity receipt; maintenance required.');
        }
        // Never clear a retired marker, including when a previously removed row is restored.
    }

    /** @param array{correlation:string,binding:string,origin:string,activity_id:int} $receipt */
    private function same(stdClass $stored, array $receipt): bool
    {
        return $stored->correlation === $receipt['correlation'] && $stored->binding === $receipt['binding']
            && $stored->origin === $receipt['origin'] && (string) $stored->activity_id === (string) $receipt['activity_id'];
    }

    private function assertStorage(Connection $connection): void
    {
        $schema = $connection->getSchemaBuilder();

        if (! $schema->hasColumns(self::TABLE, ['correlation', 'binding', 'origin', 'activity_id', 'retired'])
            || ! $schema->hasIndex(self::TABLE, ['correlation'], 'primary')) {
            throw new RuntimeException('Activity claim preservation schema is incomplete.');
        }
    }

    private function installedOrLegacy(Connection $connection): bool
    {
        $schema = $connection->getSchemaBuilder();

        if ($schema->hasTable(self::TABLE)) {
            $this->assertStorage($connection);
            // The readiness marker must have been set only after complete historical preservation.
            $marker = $connection->table('moontrail_version_store')->where('id', 1)->useWritePdo()->first();

            if ($marker === null || ! (bool) ($marker->activity_claims_ready ?? false)) {
                throw new RuntimeException('Activity claim preservation is incomplete.');
            }

            return true;
        }

        if ($schema->hasTable('moontrail_identity_upgrades') && $connection->table('moontrail_identity_upgrades')->where('scope', 'core')->where('phase', 'complete')->useWritePdo()->exists()) {
            throw new RuntimeException('Activity claim preservation is incomplete.');
        }

        return false; // Historical pre-widening V1 fixtures/hosts until their reviewed upgrade.
    }
}
