<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Activity\DatabaseActivityAdapter;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Contracts\ActivityRecordContract;
use MoonShine\MoonTrail\Contracts\ModelBackedActivityRecordContract;
use MoonShine\MoonTrail\Contracts\ScopedActivityQueryContract;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use ReflectionClass;
use Spatie\Activitylog\Models\Activity;
use Throwable;

final class ActivityAuthorizationResolver
{
    public function authorize(ActivityRecordContract $activity): void
    {
        $authorization = app(RecordAuthorizationResolver::class);
        $authorization->assertContext();

        // Custom records need a proven origin too; an arbitrary DTO cannot assert one.
        $model = $activity instanceof ModelBackedActivityRecordContract
            ? $activity->model()
            : ($activity instanceof Model ? $activity : null);

        if (! $model instanceof Model) {
            throw new AuthorizationException('Viewing this record is denied.');
        }

        $authorization->assertConnection($model);
        $attributes = $model->getAttributes();
        $type = $attributes['subject_type'] ?? null;
        $key = $attributes['subject_id'] ?? null;

        if (! is_string($type) || $activity->getSubjectType() !== $type || ! $this->sameKey($activity->getSubjectId(), $key)) {
            throw new AuthorizationException('Viewing this record is denied.');
        }
        $subject = $authorization->subject($type, $key);

        if (! array_key_exists('log_name', $attributes)
            || ($attributes['log_name'] !== null && ! is_string($attributes['log_name']))
            || ! app(ActivityLogVisibility::class)->allows($authorization->assertContext(), $subject, $attributes['log_name'])) {
            throw new AuthorizationException('Viewing this record is denied.');
        }
    }

    /** @param ActivityQueryContract<Model> $query */
    public function find(ActivityQueryContract $query, int|string $id, ?Model $subject = null): ?ActivityRecordContract
    {
        if (! $query instanceof ScopedActivityQueryContract) {
            return null;
        }

        try {
            $authorization = app(RecordAuthorizationResolver::class);
            $authorization->assertContext();
            $class = $query->modelClass();

            if (ActivityRuntime::current()->configuredDriver === 'custom' && $class !== ActivityRuntime::current()->configuredActivityModel) {
                return null;
            }

            if (! is_a($class, MoonTrailActivity::class, true)
                && ! is_a($class, Activity::class, true)
                && ! is_a($class, ModelBackedActivityRecordContract::class, true)) {
                return null;
            }

            $reflection = new ReflectionClass($class);

            if (! $reflection->isInstantiable() || ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
                return null;
            }

            $prototype = new $class;
            $authorization->assertConnection($prototype);

            if (! $prototype->getConnection()->getSchemaBuilder()->hasColumns($prototype->getTable(), [
                $prototype->getKeyName(), 'subject_type', 'subject_id', 'log_name',
            ])) {
                return null;
            }
            // Scope the identity read to the host-asserted origin before loading JSON or relations.
            $identity = $prototype->newQuery()->withoutEagerLoads()
                ->select([$prototype->getKeyName(), 'subject_type', 'subject_id', 'log_name'])
                ->find($id);

            if (! $identity instanceof Model) {
                return null;
            }

            $identityRecord = app(ActivityRecordFactory::class)->fromModel($identity);

            if ($subject instanceof Model) {
                $authorization->authorizeModel($subject);

                if ($identityRecord->getSubjectType() !== $subject->getMorphClass()
                    || ! $this->sameKey($identityRecord->getSubjectId(), $subject->getKey())) {
                    return null;
                }
            }

            $this->authorize($identityRecord);
            /** @var Builder<Model> $raw */
            $raw = $prototype->newQuery()->withoutEagerLoads();
            $type = $identityRecord->getSubjectType();
            $key = $identityRecord->getSubjectId();

            if ($type === null || (! is_string($key) && ! is_int($key))) {
                return null;
            }

            ExactReadPredicate::where($raw, 'subject_type', $type);
            ExactReadPredicate::where($raw, 'subject_id', $key);
            $log = $identity->getAttribute('log_name');

            if ($log === null) {
                $raw->whereNull('log_name');
            } elseif (is_string($log)) {
                ExactReadPredicate::where($raw, 'log_name', $log);
            } else {
                return null;
            }
            $model = $raw->find($id);

            if (! $model instanceof Model) {
                return null;
            }

            $record = $model instanceof MoonTrailActivity
                ? new DatabaseActivityAdapter($model)
                : app(ActivityRecordFactory::class)->fromModel($model);

            if ((string) $record->getId() !== (string) $identityRecord->getId()
                || $record->getSubjectType() !== $identityRecord->getSubjectType()
                || ! $this->sameKey($record->getSubjectId(), $identityRecord->getSubjectId())) {
                return null;
            }

            $this->authorize($record);

            return $record;
        } catch (Throwable) {
            return null;
        }
    }

    public function canView(ActivityRecordContract $activity): bool
    {
        try {
            $this->authorize($activity);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    private function sameKey(mixed $left, mixed $right): bool
    {
        return (is_int($left) || is_string($left))
            && (is_int($right) || is_string($right))
            && (string) $left === (string) $right;
    }
}
