<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Gate;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Provenance\ActivityProvenance;
use MoonShine\MoonTrail\Versioning\VersionIdentity;
use MoonShine\MoonTrail\Versioning\VersionStore;
use ReflectionClass;
use Throwable;

/** User-facing record boundary. Raw ORM and versioning APIs remain trusted host APIs. */
final class RecordAuthorizationResolver
{
    public function assertContext(): Model
    {
        $user = app(MoonTrailAuthResolver::class)->resolveUser();
        $connection = config('moontrail.authorization.isolated_connection');

        if (! $user instanceof Model || ! is_string($connection) || $connection === '') {
            throw new AuthorizationException('Viewing this record is denied.');
        }

        try {
            VersionIdentity::modelKey($user);
        } catch (Throwable) {
            $this->denyPrivacy();
        }

        return $user;
    }

    public function assertConnection(Model $model): void
    {
        $this->assertContext();

        if ($model->getConnection()->getName() !== config('moontrail.authorization.isolated_connection')) {
            throw new AuthorizationException('Viewing this record is denied.');
        }
    }

    public function subject(?string $type, mixed $id, bool $current = false): Model
    {
        $user = $this->assertContext();
        $class = $this->subjectClass($type);

        try {
            $id = VersionIdentity::canonicalKey($id);
        } catch (Throwable) {
            $this->denyPrivacy();
        }

        $prototype = new $class;

        if ($prototype->getKeyType() !== 'string' && ! VersionIdentity::decimal($id)) {
            $this->denyPrivacy();
        }
        $this->assertConnection($prototype);

        if (! $prototype->getConnection()->getSchemaBuilder()->hasTable($prototype->getTable())) {
            throw new AuthorizationException('Viewing this record is denied.');
        }

        $query = $prototype->newQuery()->withoutEagerLoads();

        if (in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }

        if ($current) {
            $query->useWritePdo();

            if ($prototype->getConnection()->transactionLevel() > 0) {
                $query->sharedLock();
            }
        }

        try {
            $subject = $query->find($id);

            if (! $subject instanceof Model || VersionIdentity::modelKey($subject) !== $id) {
                $this->denyPrivacy();
            }
        } catch (Throwable) {
            $this->denyPrivacy();
        }

        if (method_exists($subject, 'trashed') && $subject->trashed()
            && ! Gate::forUser($user)->allows('viewMoonTrailArchive', $subject)) {
            throw new AuthorizationException('Viewing this record is denied.');
        }

        if (! Gate::forUser($user)->allows('view', $subject)) {
            throw new AuthorizationException('Viewing this record is denied.');
        }

        try {
            SensitiveDataPolicy::for($subject);
        } catch (Throwable) {
            $this->denyPrivacy();
        }

        return $subject;
    }

    public function authorizeModel(Model $model): void
    {
        $this->assertConnection($model);
        $alias = array_search($model::class, Relation::morphMap(), true);

        try {
            $key = VersionIdentity::modelKey($model);
        } catch (Throwable) {
            $this->denyPrivacy();
        }
        $this->subject($alias === false ? $model::class : (string) $alias, $key);
    }

    /**
     * V1c proves owned associations, but mixed isolated histories would still leak
     * via raw version ordinals, gaps, rollback labels and legacy/unverified rows.
     * Until a separately proven visible-ordinal/opaque-target contract exists,
     * every user-facing version read/metadata/rollback remains unavailable when
     * any isolated log is configured (even for an authorized isolated-log viewer).
     */
    public function versionHistoryAvailable(): bool
    {
        return config('moontrail.isolated_log_names', []) === [];
    }

    public function assertVersionHistoryAvailable(): void
    {
        if (! $this->versionHistoryAvailable()) {
            throw new AuthorizationException('Version history is unavailable.');
        }
    }

    /** @return Builder<ModelVersion> */
    public function versions(Model $subject): Builder
    {
        $this->assertVersionHistoryAvailable();
        $this->assertConnection($subject);
        $alias = array_search($subject::class, Relation::morphMap(), true);
        $fresh = $this->subject($alias === false ? $subject::class : (string) $alias, $subject->getKey(), current: true);

        try {
            if (VersionIdentity::for($subject) != VersionIdentity::for($fresh)) {
                $this->denyPrivacy();
            }
        } catch (Throwable) {
            $this->denyPrivacy();
        }
        $this->assertVersionPolicy($fresh);

        return $this->trustedVersionQuery($fresh);
    }

    /** Read version identity only before authorizing its subject; never expose a denied snapshot. */
    public function version(int|string $id, ?Model $subject = null, bool $metadataOnly = false): ModelVersion
    {
        $this->assertVersionHistoryAvailable();

        $query = ($subject instanceof Model ? $this->versions($subject) : $this->versionQuery())
            ->select(['id', 'versionable_type', 'versionable_id']);

        $identity = $query->find($id);

        if (! $identity instanceof ModelVersion || ! $this->sameKey($identity->getKey(), $id)) {
            throw new AuthorizationException('Viewing this record is denied.');
        }

        if ($subject instanceof Model && ($identity->versionable_type !== $subject->getMorphClass()
            || ! $this->sameKey($identity->versionable_id, $subject->getKey()))) {
            throw new AuthorizationException('Viewing this record is denied.');
        }

        $authorized = $this->subject($identity->versionable_type, $identity->versionable_id, current: true);
        $this->assertVersionPolicy($authorized);
        $query = $this->trustedVersionQuery($authorized);

        try {
            $version = $metadataOnly ? $query->find($identity->id, [...VersionViewMetadata::COLUMNS, ...ActivityProvenance::COLUMNS]) : $query->find($identity->id);
        } catch (Throwable) {
            $this->denyPrivacy();
        }

        if (! $version instanceof ModelVersion) {
            throw new AuthorizationException('Viewing this record is denied.');
        }

        return $version;
    }

    /** Re-resolve exact authorized metadata without hydrating a snapshot or trusting a displayed reference. */
    public function versionMetadata(ModelVersion $reference, ?Model $subject = null): ModelVersion
    {
        $this->assertVersionHistoryAvailable();
        $this->assertConnection($reference);
        $subject ??= $this->subject($reference->versionable_type, $reference->versionable_id, current: true);

        try {
            $version = $this->versions($subject)->whereKey($reference->getKey())->first([...VersionViewMetadata::COLUMNS, ...ActivityProvenance::COLUMNS]);
        } catch (Throwable) {
            $this->denyPrivacy();
        }

        if (! $version instanceof ModelVersion || $version->versionable_type !== $reference->versionable_type || ! $this->sameKey($version->versionable_id, $reference->versionable_id)) {
            throw new AuthorizationException('Viewing this record is denied.');
        }

        return $version;
    }

    public function assertRollbackProvenance(ModelVersion $version, Model $subject): void
    {
        $this->assertVersionHistoryAvailable();

        if (! (new ActivityProvenance)->canRollback($version, $subject)) {
            throw new AuthorizationException('Rollback is denied.');
        }
    }

    private function assertVersionPolicy(Model $subject): void
    {
        try {
            SensitiveDataPolicy::for($subject, version: true);
        } catch (Throwable) {
            $this->denyPrivacy();
        }
    }

    private function denyPrivacy(): never
    {
        throw new AuthorizationException('Viewing this record is denied.');
    }

    /** @return class-string<Model> */
    private function subjectClass(?string $type): string
    {
        $mapped = $type === null ? null : Relation::getMorphedModel($type);
        $class = $mapped ?? $type;
        $configured = config('moontrail.authorization.subject_classes', []);
        $trusted = is_string($class) && ($mapped !== null
            || (! Relation::requiresMorphMap() && (
                (is_array($configured) && in_array($class, $configured, true))
                || array_key_exists($class, Gate::policies())
            )));

        if (! $trusted || ! is_subclass_of($class, Model::class)) {
            throw new AuthorizationException('Viewing this record is denied.');
        }

        $reflection = new ReflectionClass($class);

        if (! $reflection->isInstantiable() || ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
            throw new AuthorizationException('Viewing this record is denied.');
        }

        return $class;
    }

    /** @return Builder<ModelVersion> */
    private function trustedVersionQuery(Model $subject): Builder
    {
        try {
            return (new VersionStore)->query($subject);
        } catch (Throwable) {
            $this->denyPrivacy();
        }
    }

    private function sameKey(mixed $left, mixed $right): bool
    {
        return (is_int($left) || is_string($left)) && (is_int($right) || is_string($right))
            && (string) $left === (string) $right;
    }

    /** @return Builder<ModelVersion> */
    private function versionQuery(): Builder
    {
        $this->assertVersionHistoryAvailable();
        $prototype = new ModelVersion;
        $this->assertConnection($prototype);

        try {
            (new VersionStore)->uuid($prototype->getConnection());
        } catch (Throwable) {
            $this->denyPrivacy();
        }

        return $prototype->newQuery()->withoutEagerLoads();
    }
}
