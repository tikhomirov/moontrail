<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Contracts\ActivityScopeProvider;
use MoonShine\MoonTrail\Contracts\ModelBackedActivityRecordContract;
use MoonShine\MoonTrail\Contracts\ScopedActivityQueryContract;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use Spatie\Activitylog\Models\Activity;
use Throwable;

final readonly class ActivityScopeResolver
{
    public const MAX_IDENTITIES = 200;

    /**
     * @param ActivityQueryContract<Model> $query
     */
    public function __construct(private ActivityQueryContract $query) {}

    /** lockedLog is a host-selected component parameter, never a request/filter parameter. */
    public function read(?Model $subject = null, ?string $lockedLog = null): AuthorizedActivityRead
    {
        try {
            $authorization = app(RecordAuthorizationResolver::class);
            $actor = $authorization->assertContext();
            SensitiveDataPolicy::for();

            if (! $this->query instanceof ScopedActivityQueryContract) {
                return new AuthorizedActivityRead(null, false);
            }

            $logs = MoonTrailConfig::isolatedLogNames();

            // Reserve bind budget under SQLite's conservative 999-variable limit.
            if (count($logs) > 50 || ($lockedLog !== null && ($lockedLog === '' || mb_strlen($lockedLog) > 512))) {
                return new AuthorizedActivityRead(null, false);
            }

            $identities = $this->identities($actor, $subject, $lockedLog);

            if ($identities === null) {
                return new AuthorizedActivityRead(null, false);
            }

            if ($identities === []) {
                return new AuthorizedActivityRead(null, true);
            }

            $class = $this->query->modelClass();

            if (ActivityRuntime::current()->configuredDriver === 'custom' && $class !== ActivityRuntime::current()->configuredActivityModel) {
                return new AuthorizedActivityRead(null, false);
            }

            if (! is_a($class, MoonTrailActivity::class, true)
                && ! is_a($class, Activity::class, true)
                && ! is_a($class, ModelBackedActivityRecordContract::class, true)) {
                return new AuthorizedActivityRead(null, false);
            }

            $prototype = new $class;
            $authorization->assertConnection($prototype);
            $connection = $prototype->getConnection();
            // Verify dialect before any storage metadata.
            ExactReadPredicate::expression($connection->getDriverName(), 'subject_type');

            if (! $connection->getSchemaBuilder()->hasColumns($prototype->getTable(), [
                $prototype->getKeyName(), 'subject_type', 'subject_id', 'log_name', 'event', 'created_at',
            ])) {
                return new AuthorizedActivityRead(null, false);
            }

            /** @var Builder<Model> $builder */
            $builder = $prototype->newQuery()->withoutEagerLoads();
            $builder->where(static function (Builder $group) use ($identities): void {
                foreach ($identities as $identity) {
                    $group->orWhere(static function (Builder $pair) use ($identity): void {
                        ExactReadPredicate::where($pair, 'subject_type', $identity['type']);
                        ExactReadPredicate::where($pair, 'subject_id', $identity['id']);
                    });
                }
            });

            if ($lockedLog !== null) {
                ExactReadPredicate::where($builder, 'log_name', $lockedLog);
            } elseif ($logs !== []) {
                $builder->where(static function (Builder $visible) use ($logs): void {
                    $visible->whereNull('log_name')->orWhere(static function (Builder $notIsolated) use ($logs): void {
                        foreach ($logs as $log) {
                            ExactReadPredicate::where($notIsolated, 'log_name', $log, negated: true);
                        }
                    });
                });
            }

            return new AuthorizedActivityRead($builder, true, $lockedLog);
        } catch (Throwable) {
            return new AuthorizedActivityRead(null, false);
        }
    }

    /** @return list<array{type:string,id:int|string}>|null */
    private function identities(Model $actor, ?Model $subject, ?string $lockedLog): ?array
    {
        $authorization = app(RecordAuthorizationResolver::class);
        $visibility = app(ActivityLogVisibility::class);

        if ($subject instanceof Model) {
            $authorization->authorizeModel($subject);
            $key = $subject->getKey();

            if ((! is_int($key) && ! is_string($key)) || ! $visibility->allows($actor, $subject, $lockedLog)) {
                return null;
            }

            return [['type' => $subject->getMorphClass(), 'id' => $key]];
        }

        if (! app()->bound(ActivityScopeProvider::class)) {
            return null;
        }

        $candidates = [];
        $seen = 0;

        foreach (app(ActivityScopeProvider::class)->subjects($actor) as $candidate) {
            if (++$seen > self::MAX_IDENTITIES || ! is_array($candidate)) {
                return null;
            }

            $type = $candidate['type'] ?? null;
            $key = $candidate['id'] ?? null;

            if (! is_string($type) || $type === '' || mb_strlen($type) > 1024
                || (! is_int($key) && ! is_string($key)) || (string) $key === '' || mb_strlen((string) $key) > 512) {
                return null;
            }

            $candidates[serialize([$type, (string) $key])] = ['type' => $type, 'id' => $key];
        }

        $approved = [];

        foreach ($candidates as $candidate) {
            try {
                $model = $authorization->subject($candidate['type'], $candidate['id']);

                if ($model->getMorphClass() === $candidate['type'] && $visibility->allows($actor, $model, $lockedLog)) {
                    $approved[] = $candidate;
                }
            } catch (AuthorizationException) {
                // Enumeration cannot grant view permission.
            }
        }

        return $approved;
    }
}
