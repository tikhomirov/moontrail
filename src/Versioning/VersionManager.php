<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Versioning;

use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Contracts\VersionManagerContract;
use MoonShine\MoonTrail\Diff\DiffComputer;
use MoonShine\MoonTrail\Diff\FieldChange;
use MoonShine\MoonTrail\Events\VersionCreated;
use MoonShine\MoonTrail\Exceptions\VersionLimitExceededException;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Provenance\ActivityProvenance;
use MoonShine\MoonTrail\Provenance\ActivityWriteResult;
use MoonShine\MoonTrail\Provenance\ActivityWriteStatus;
use MoonShine\MoonTrail\Support\ActivityModelResolver;
use MoonShine\MoonTrail\Support\AuditPayloadSanitizer;
use MoonShine\MoonTrail\Support\CommittedEvent;
use MoonShine\MoonTrail\Support\IdentityStorage;
use MoonShine\MoonTrail\Support\MoonTrailAuthResolver;
use MoonShine\MoonTrail\Support\MoonTrailConfig;
use MoonShine\MoonTrail\Support\MoonTrailLogger;
use RuntimeException;
use Spatie\Activitylog\Traits\LogsActivity;

final readonly class VersionManager implements VersionManagerContract
{
    public function __construct(
        ActivityModelResolver $activityModelResolver,
        private MoonTrailLogger $logger,
        private MoonTrailAuthResolver $authResolver = new MoonTrailAuthResolver,
    ) {
        // Retained constructor parameter for legacy host factories; provenance no longer resolves a latest runtime activity.
        unset($activityModelResolver);
    }

    public function createVersion(Model $model, string $event, ?int $activityId = null): ModelVersion
    {
        // The legacy integer is deliberately unverified. A null is a trusted host request for version-only capture.
        return $this->append($model, $event, ActivityWriteResult::unverified($activityId === null ? ActivityWriteStatus::NotRequested : ActivityWriteStatus::ExternalUnverified, $activityId), false);
    }

    public function createRollbackVersion(Model $model, int $targetVersion): ModelVersion
    {
        return $this->append($model, 'rolled_back', ActivityWriteResult::unverified(in_array(LogsActivity::class, class_uses_recursive($model), true) ? ActivityWriteStatus::ExternalUnverified : ActivityWriteStatus::NotRequested), false, $targetVersion);
    }

    /** Package observer path only; the captured raw original is trusted at the actual hard-delete event. */
    public function recordHardDeletion(Model $model, ?int $activityId): ModelVersion
    {
        if ($model->exists) {
            throw new RuntimeException('Expected an actual hard-deleted subject.');
        }

        return $this->append($model, 'deleted', ActivityWriteResult::unverified($activityId === null ? ActivityWriteStatus::NotRequested : ActivityWriteStatus::ExternalUnverified, $activityId), true);
    }

    /** Package observer capability; the owned evidence is rechecked under the version transaction. */
    public function recordObservedVersion(Model $model, string $event, ActivityWriteResult $activity): ModelVersion
    {
        return $this->append($model, $event, $activity, $event === 'deleted' && ! $model->exists);
    }

    public function enforceLimit(Model $model): void
    {
        $limit = MoonTrailConfig::versionLimit();

        if ($limit > 0 && MoonTrailConfig::versionOnLimit() === 'prevent' && (new VersionStore)->query($model)->count() >= $limit) {
            throw new VersionLimitExceededException('Version limit reached.');
        }
    }

    public function getVersion(Model $model, int $version): ?ModelVersion
    {
        return (new VersionStore)->query($model)
            ->where('version', $version)
            ->first();
    }

    /**
     * @return array<string, FieldChange>
     */
    public function diff(ModelVersion $from, ModelVersion $to): array
    {
        $store = new VersionStore;
        $subject = $store->referenceSubject($from);

        if (VersionIdentity::for($subject) != VersionIdentity::for($store->referenceSubject($to))) {
            throw new RuntimeException('Version reference is unavailable.');
        }

        return DiffComputer::compute(
            before: $from->snapshot,
            after: $to->snapshot,
            subject: $subject,
            version: true,
        );
    }

    /**
     * @return array<string, FieldChange>
     */
    public function diffWithCurrent(ModelVersion $version, Model $model): array
    {
        $store = new VersionStore;
        $store->connection($model);

        if (VersionIdentity::for($store->referenceSubject($version)) != VersionIdentity::for($model)) {
            throw new RuntimeException('Version reference is unavailable.');
        }

        return DiffComputer::compute(
            before: $version->snapshot,
            after: $model->getAttributes(),
            subject: $model,
            version: true,
        );
    }

    private function append(Model $model, string $event, ActivityWriteResult $activity, bool $hardDeleted, ?int $rollbackTo = null): ModelVersion
    {
        $store = new VersionStore;
        $connection = $store->connection($model);
        $identity = VersionIdentity::for($model, false);
        $callerAnchor = VersionIdentity::for($model, createdCapture: $event === 'created')->anchor;
        $store->uuid($connection);
        $schema = $connection->getSchemaBuilder();

        if (! $schema->hasColumns('model_versions', ['activity_provenance', 'activity_correlation']) || ! $schema->hasIndex('model_versions', ['activity_correlation'], 'unique')) {
            throw new RuntimeException('Version provenance migration is incomplete.');
        }
        $author = $this->authResolver->resolveUser();
        $authorKey = $author instanceof Model ? VersionIdentity::modelKey($author) : null;
        IdentityStorage::assertCompatible(new ModelVersion, ['versionable_id' => $identity->key, 'author_id' => $authorKey]);
        $version = $connection->transaction(function () use ($store, $connection, $model, $identity, $callerAnchor, $event, $activity, $hardDeleted, $rollbackTo, $author, $authorKey): ModelVersion {
            // SQLite must reserve the writer before any snapshot/ledger read. This statement
            // also works when called within an existing host transaction.
            if ($connection->getDriverName() === 'sqlite') {
                $connection->table('moontrail_version_store')->where('id', 1)->update(['ready' => $connection->raw('ready')]);
            }
            $fresh = $model->newQueryWithoutScopes()->withoutEagerLoads()->whereKey($model->getKey())->lockForUpdate()->first();

            if ($hardDeleted) {
                if ($fresh instanceof Model || $model->exists) {
                    throw new RuntimeException('Deleted subject identity was reused.');
                }
                $fresh = $model->newInstance([], false);
                $fresh->setRawAttributes($model->getRawOriginal(), true);
            } elseif (! $fresh instanceof Model) {
                throw new RuntimeException('Version subject is unavailable.');
            }

            if (VersionIdentity::for($fresh, false) != $identity) {
                throw new RuntimeException('Version identity is unavailable.');
            }
            $identity = VersionIdentity::for($fresh);

            if ($callerAnchor !== $identity->anchor) {
                throw new RuntimeException('Version subject incarnation changed.');
            }
            $ledger = $store->lockLedger($connection, $identity, $hardDeleted);
            $query = $store->lockedQuery($connection, $identity, $ledger);
            $limit = MoonTrailConfig::versionLimit();
            $high = $ledger['high_water'];
            // MySQL's repeatable-read snapshot may predate a concurrent prune which won
            // the ledger lock. All mutation decisions use current locking reads.
            $latest = (clone $query)->orderByDesc('version')->lockForUpdate()->first(['version']);

            if ($latest !== null && $latest->version > $high) {
                throw new RuntimeException('Version ledger is inconsistent.');
            }

            if ($high >= VersionStore::MAX_VERSION) {
                throw new RuntimeException('Version sequence exhausted.');
            }
            $next = $high + 1;
            $snapshot = app(AuditPayloadSanitizer::class)->snapshot($fresh);
            $provenance = new ActivityProvenance;
            $metadata = $provenance->bind($activity, $ledger, $next, $event);
            $provenance->claim($activity, $fresh, $event, $metadata['binding']);

            if ($limit > 0) {
                $excess = (clone $query)->orderByDesc('version')->offset($limit - 1)->limit(200)->lockForUpdate()->pluck('id');

                if ($excess->isNotEmpty() && MoonTrailConfig::versionOnLimit() === 'prevent') {
                    $this->logger->warning('version_limit_exceeded', ['max_versions' => $limit]);

                    throw new VersionLimitExceededException('Version limit reached.');
                }

                while ($excess->isNotEmpty()) {
                    $deleted = (clone $query)->whereKey($excess->all())->toBase()->delete();

                    if ($deleted !== $excess->count()) {
                        throw new RuntimeException('Version retention failed.');
                    }
                    $excess = (clone $query)->orderByDesc('version')->offset($limit - 1)->limit(200)->lockForUpdate()->pluck('id');
                }
            }
            $version = new ModelVersion;
            $version->forceFill([
                'versionable_type'     => $identity->type, 'versionable_id' => $identity->key,
                'identity_digest'      => $ledger['digest'], 'identity_generation' => $ledger['generation'],
                'version'              => $next, 'snapshot' => $snapshot,
                'activity_id'          => $activity->activityId,
                'activity_provenance'  => (new ActivityProvenance)->bind($activity, $ledger, $next, $event),
                'activity_correlation' => $activity->evidence['correlation'] ?? null,
                'author_type'          => $author instanceof Model ? $author->getMorphClass() : null,
                'author_id'            => $authorKey, 'event' => $event,
                'is_rollback'          => $rollbackTo !== null, 'rollback_to_version' => $rollbackTo,
            ]);

            if (! $version->save()) {
                throw new RuntimeException('Version append was cancelled.');
            }
            $updated = $connection->table('moontrail_version_ledger')->where('identity_digest', $ledger['digest'])
                ->where('high_water', $high)->update(['high_water' => $next, 'retired' => $hardDeleted]);

            if ($updated !== 1) {
                throw new RuntimeException('Version ledger update failed.');
            }

            return $version;
        });

        CommittedEvent::dispatch($connection, new VersionCreated($model, $version));

        return $version;
    }
}
