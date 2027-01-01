<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Versioning;

use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Provenance\SpentActivityClaims;
use MoonShine\MoonTrail\Support\ExactReadPredicate;
use RuntimeException;
use stdClass;

final class VersionStore
{
    public const MAX_VERSION = 2147483647;

    public static function origin(Connection $connection): string
    {
        $driver = $connection->getDriverName();
        $catalog = match ($driver) {
            'sqlite'           => $connection->getDatabaseName() === ':memory:' ? ':memory:' : (realpath($connection->getDatabaseName()) ?: $connection->getDatabaseName()),
            'mysql', 'mariadb' => $connection->selectOne('SELECT DATABASE() AS catalog', [], false),
            'pgsql'            => $connection->selectOne('SELECT current_database() AS catalog, current_schema() AS schema', [], false),
            default            => throw new RuntimeException('Unsupported version store.'),
        };

        // Host/port/socket are part of physical binding; never store the raw connection configuration or credentials.
        return hash('sha256', json_encode([$driver, $catalog, $connection->getTablePrefix(), $connection->getConfig('host'), $connection->getConfig('port'), $connection->getConfig('unix_socket')], JSON_THROW_ON_ERROR));
    }

    public function connection(Model $subject): Connection
    {
        $connection = $subject->getConnection();

        if ($connection !== (new ModelVersion)->getConnection()) {
            throw new RuntimeException('Version store origin mismatch.');
        }

        return $connection;
    }

    public function uuid(Connection $connection, bool $current = false): string
    {
        $query = $connection->table('moontrail_version_store')->where('id', 1)->useWritePdo();
        $store = ($current ? $query->sharedLock() : $query)->first();

        if ($store === null || (int) $store->ready !== 1 || (isset($store->activity_claims_ready) && ! (bool) $store->activity_claims_ready) || ! is_string($store->store_uuid) || $store->origin_digest !== self::origin($connection)) {
            throw new RuntimeException('Version store is unavailable or has changed origin.');
        }

        SpentActivityClaims::assertStoreReady($connection, $store);

        return $store->store_uuid;
    }

    /**
     * Trusted maintenance only: capture an independent manifest while writers are frozen.
     *
     * @return array{store_uuid:string,epoch:string,ledgers:array<string,array{generation:string,high_water:int,retired:bool}>,activity_claims?:string}
     */
    public function restoreManifest(Connection $connection, bool $current = false): array
    {
        $storeQuery = $connection->table('moontrail_version_store')->where('id', 1)->useWritePdo();
        $store = ($current ? $storeQuery->lockForUpdate() : $storeQuery)->first();

        if ($store === null || (int) $store->ready !== 1 || (isset($store->activity_claims_ready) && ! (bool) $store->activity_claims_ready) || ! is_string($store->store_uuid)
            || $store->origin_digest !== self::origin($connection) || ! is_string($store->epoch) || $store->epoch === '') {
            throw new RuntimeException('Version restore epoch is unavailable.');
        }

        SpentActivityClaims::assertStoreReady($connection, $store);
        $ledgerQuery = $connection->table('moontrail_version_ledger')->useWritePdo()->orderBy('identity_digest');

        if ($current) {
            $ledgerQuery->lockForUpdate();
        }

        $ledgers = [];

        foreach ($ledgerQuery->cursor() as $row) {
            $ledgers[(string) $row->identity_digest] = ['generation' => (string) $row->generation, 'high_water' => (int) $row->high_water, 'retired' => (bool) $row->retired];
        }

        $manifest = ['store_uuid' => $store->store_uuid, 'epoch' => $store->epoch, 'ledgers' => $ledgers];

        if (isset($store->activity_claims_ready)) {
            $manifest['activity_claims'] = (new SpentActivityClaims)->manifestDigest($connection, $current);
        }

        return $manifest;
    }

    /**
     * Only an explicitly verified latest frozen backup may resume the same origin.
     * Missing or lower watermarks are not silently restored. V1b binds confirmations to epoch.
     *
     * @param array{store_uuid:string,epoch:string,ledgers:array<string,array{generation:string,high_water:int,retired:bool}>,activity_claims?:string} $manifest
     */
    public function rotateRestoredEpoch(Connection $connection, array $manifest): string
    {
        return $connection->transaction(function () use ($connection, $manifest): string {
            if ($connection->getDriverName() === 'sqlite') {
                $connection->table('moontrail_version_store')->where('id', 1)->update(['ready' => $connection->raw('ready')]);
            }

            // A maintenance rotation must compare current locking reads even when
            // the caller already established an older MySQL RR snapshot.
            if ($this->restoreManifest($connection, current: true) !== $manifest) {
                throw new RuntimeException('Backup version manifest mismatch; writes must remain frozen.');
            }
            $epoch = (string) Str::uuid();
            $connection->table('moontrail_version_store')->where('id', 1)->update(['epoch' => $epoch]);

            return $epoch;
        });
    }

    /** @return Builder<ModelVersion> */
    public function query(Model $model): Builder
    {
        return $this->scope(ModelVersion::query()->withoutEagerLoads(), $model);
    }

    /**
     * @param Builder<ModelVersion> $query
     * @return Builder<ModelVersion>
     */
    public function scope(Builder $query, Model $model): Builder
    {
        $connection = $this->connection($model);

        if ($query->getModel()->getConnection() !== $connection) {
            throw new RuntimeException('Version store origin mismatch.');
        }
        $uuid = $this->uuid($connection);
        $identity = VersionIdentity::for($model);
        $current = $model->newQueryWithoutScopes()->withoutEagerLoads()->whereKey($model->getKey())->useWritePdo();

        if ($connection->transactionLevel() > 0) {
            $current->sharedLock();
        }
        $fresh = $current->first();

        if (! $fresh instanceof Model || VersionIdentity::for($fresh) != $identity) {
            throw new RuntimeException('Version subject incarnation changed.');
        }
        $digest = VersionIdentity::digest($uuid, $identity->type, $identity->key);
        $row = $connection->table('moontrail_version_ledger')->where('identity_digest', $digest)->useWritePdo()->first();

        if ($row === null) {
            return $query->whereRaw('1 = 0');
        }
        $this->verify($row, $identity, $digest);
        ExactReadPredicate::where($query, 'versionable_type', $identity->type);
        ExactReadPredicate::where($query, 'versionable_id', $identity->key);

        ExactReadPredicate::where($query, 'identity_digest', $digest);
        ExactReadPredicate::where($query, 'identity_generation', (string) $row->generation);

        return $query->useWritePdo();
    }

    /** @return array{digest:string,generation:string,high_water:int} */
    public function lockLedger(Connection $connection, VersionIdentity $identity, bool $existingOnly = false, bool $claimAnchor = true): array
    {
        $uuid = $this->uuid($connection, current: true);
        $digest = VersionIdentity::digest($uuid, $identity->type, $identity->key);

        // Insert-or-ignore is the first ledger mutation, concurrent first writers converge on one row.
        if (! $existingOnly) {
            $connection->table('moontrail_version_ledger')->insertOrIgnore([
                'identity_digest' => $digest, 'subject_type' => $identity->type, 'subject_key' => $identity->key,
                'subject_class'   => $identity->class, 'subject_table' => $identity->table,
                'subject_anchor'  => $identity->anchor, 'generation' => (string) Str::uuid(),
                'high_water'      => 0, 'retired' => false,
            ]);
        }
        $row = $connection->table('moontrail_version_ledger')->where('identity_digest', $digest)->lockForUpdate()->first();

        if ($row === null) {
            throw new RuntimeException('Version identity is unavailable.');
        }
        $this->verify($row, $identity, $digest);

        if ($claimAnchor && $row->subject_anchor === null && $identity->anchor !== null) {
            $connection->table('moontrail_version_ledger')->where('identity_digest', $digest)->update(['subject_anchor' => $identity->anchor]);
        }
        // An alias/class transition cannot silently fork history for the same stable class and key.
        $other = $connection->table('moontrail_version_ledger')->where('subject_class', $identity->class)
            ->where('subject_key', $identity->key)->where('identity_digest', '!=', $digest)->sharedLock()->first();

        if ($other !== null) {
            throw new RuntimeException('Version identity requires explicit migration.');
        }

        return ['digest' => $digest, 'generation' => (string) $row->generation, 'high_water' => (int) $row->high_water];
    }

    /**
     * Mutations must use the exact lock-verified ledger identity, not a second
     * consistent read which may predate the ledger in an outer RR transaction.
     *
     * @param array{digest:string,generation:string,high_water:int} $ledger
     * @return Builder<ModelVersion>
     */
    public function lockedQuery(Connection $connection, VersionIdentity $identity, array $ledger): Builder
    {
        if ($connection->transactionLevel() < 1 || $connection !== (new ModelVersion)->getConnection()) {
            throw new RuntimeException('Version mutation requires a verified transaction.');
        }
        $query = ModelVersion::query()->withoutEagerLoads();
        ExactReadPredicate::where($query, 'versionable_type', $identity->type);
        ExactReadPredicate::where($query, 'versionable_id', $identity->key);
        ExactReadPredicate::where($query, 'identity_digest', $ledger['digest']);
        ExactReadPredicate::where($query, 'identity_generation', $ledger['generation']);

        return $query->useWritePdo();
    }

    public function pruneBefore(DateTimeInterface $cutoff, ?string $modelClass = null): int
    {
        $connection = (new ModelVersion)->getConnection();
        $this->uuid($connection);
        $count = 0;
        $digests = $connection->table('moontrail_version_ledger')->select('identity_digest')->lazyById(200, 'identity_digest');

        foreach ($digests as $entry) {
            $digest = $entry->identity_digest;
            $count += $connection->transaction(function () use ($connection, $digest, $cutoff, $modelClass): int {
                if ($connection->getDriverName() === 'sqlite') {
                    $connection->table('moontrail_version_store')->where('id', 1)->update(['ready' => $connection->raw('ready')]);
                }
                $uuid = $this->uuid($connection, current: true);
                $ledger = $connection->table('moontrail_version_ledger')->where('identity_digest', $digest)->lockForUpdate()->first();

                if ($ledger === null || ($modelClass !== null && $ledger->subject_type !== $modelClass)) {
                    return 0;
                }

                if (! is_string($ledger->subject_type) || ! is_string($ledger->subject_key)
                    || VersionIdentity::digest($uuid, $ledger->subject_type, $ledger->subject_key) !== $digest) {
                    throw new RuntimeException('Version ledger is inconsistent.');
                }

                if ((bool) $ledger->retired && ! $this->knownRetiredIdentity($connection, $ledger)) {
                    return 0;
                }
                $query = ModelVersion::query()->where('identity_digest', $digest)->where('identity_generation', $ledger->generation)
                    ->where('created_at', '<', $cutoff);
                ExactReadPredicate::where($query, 'identity_digest', $digest);
                ExactReadPredicate::where($query, 'identity_generation', (string) $ledger->generation);
                ExactReadPredicate::where($query, 'versionable_type', $ledger->subject_type);
                ExactReadPredicate::where($query, 'versionable_id', $ledger->subject_key);

                return (int) $query->toBase()->delete();
            });
        }

        return $count;
    }

    /** Resolves only a verified durable version reference, never arbitrary stored morph classes. */
    public function referenceSubject(ModelVersion $version): Model
    {
        $connection = $version->getConnection();

        if ($connection !== (new ModelVersion)->getConnection()) {
            throw new RuntimeException('Version store origin mismatch.');
        }
        $uuid = $this->uuid($connection);
        $key = VersionIdentity::canonicalKey($version->versionable_id);
        $type = $version->versionable_type;
        $digest = VersionIdentity::digest($uuid, $type, $key);
        $row = $connection->table('moontrail_version_ledger')->where('identity_digest', $digest)->useWritePdo()->first();

        if ($row === null || (bool) $row->retired || $row->identity_digest !== $digest
            || $version->getRawOriginal('identity_digest') !== $digest
            || $version->getRawOriginal('identity_generation') !== $row->generation
            || ! is_string($row->subject_class) || ! is_subclass_of($row->subject_class, Model::class)) {
            throw new RuntimeException('Version reference is unavailable.');
        }
        $mapped = Relation::getMorphedModel($type);

        if (($mapped !== null && $mapped !== $row->subject_class)
            || ($mapped === null && ($type !== $row->subject_class || Relation::requiresMorphMap()))) {
            throw new RuntimeException('Version reference is unavailable.');
        }
        $prototype = new $row->subject_class;
        $this->connection($prototype);
        $subject = $prototype->newQueryWithoutScopes()->withoutEagerLoads()->whereKey($key)->useWritePdo()->first();

        if (! $subject instanceof Model) {
            throw new RuntimeException('Version reference is unavailable.');
        }
        $identity = VersionIdentity::for($subject);
        $this->verify($row, $identity, $digest);

        if ($identity->type !== $type || $identity->key !== $key
            || ! $this->query($subject)->whereKey($version->getKey())->exists()) {
            throw new RuntimeException('Version reference is unavailable.');
        }

        return $subject;
    }

    /** Retired legacy quarantine has no trusted class/table or competing canonical aliases. */
    private function knownRetiredIdentity(Connection $connection, stdClass $ledger): bool
    {
        if (! is_string($ledger->subject_class) || $ledger->subject_class === ''
            || ! is_string($ledger->subject_table) || $ledger->subject_table === ''
            || ! is_string($ledger->generation) || $ledger->generation === ''
            || ! is_string($ledger->subject_key)) {
            return false;
        }

        // Do not infer the original class from today's morph map or instantiate
        // a deleted subject. Retired entries remain durable; only payload ages.
        if (VersionIdentity::canonicalKey($ledger->subject_key) !== $ledger->subject_key) {
            return false;
        }

        $candidates = $connection->table('moontrail_version_ledger')
            ->where('subject_class', $ledger->subject_class)
            ->where('subject_key', $ledger->subject_key)
            ->useWritePdo()->lockForUpdate()->get();

        foreach ($candidates as $candidate) {
            if ($candidate->subject_class === $ledger->subject_class && $candidate->subject_key === $ledger->subject_key
                && $candidate->identity_digest !== $ledger->identity_digest) {
                return false;
            }
        }

        return true;
    }

    private function verify(stdClass $row, VersionIdentity $identity, string $digest): void
    {
        if ($row->identity_digest !== $digest || $row->subject_type !== $identity->type || $row->subject_key !== $identity->key
            || $row->subject_class !== $identity->class || $row->subject_table !== $identity->table || (bool) $row->retired
            || ($row->subject_anchor !== null && $row->subject_anchor !== $identity->anchor)) {
            throw new RuntimeException('Version identity is unavailable.');
        }
    }
}
