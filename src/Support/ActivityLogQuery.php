<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use MoonShine\MoonTrail\Versioning\VersionIdentity;
use Throwable;

/**
 * Applies ActivityLogFilterData to an Eloquent query builder for Activity.
 */
final class ActivityLogQuery
{
    /**
     * @template TModel of Model
     *
     * @param Builder<TModel> $builder
     * @return Builder<TModel>
     */
    public function apply(Builder $builder, ActivityLogFilterData $filters): Builder
    {
        $logName = $this->visibleLogName($filters);

        if ($logName !== null) {
            $builder->where('log_name', $logName);
        } else {
            $builder = $this->excludeIsolated($builder);
        }

        if ($filters->event !== null) {
            $builder->where('event', $filters->event);
        }

        if ($filters->subjectType !== null) {
            $builder->where(static function (Builder $query) use ($builder, $filters): void {
                $query->where('subject_type', $filters->subjectType);

                if (self::hasColumn($builder, 'model_type')) {
                    $query->orWhere('model_type', $filters->subjectType);
                }
            });
        }

        if ($filters->subjectId !== null) {
            $builder->where(static function (Builder $query) use ($builder, $filters): void {
                ExactReadPredicate::where($query, 'subject_id', $filters->subjectId);

                if (self::hasColumn($builder, 'model_id')) {
                    $query->orWhere(static fn (Builder $exact): Builder => ExactReadPredicate::where($exact, 'model_id', $filters->subjectId));
                }
            });
        }

        if ($filters->causerType !== null) {
            $builder->where('causer_type', $filters->causerType);
        }

        if ($filters->causerId !== null) {
            ExactReadPredicate::where($builder, 'causer_id', $filters->causerId);
        }

        $dateFrom = $this->parseDate($filters->dateFrom);

        if ($dateFrom instanceof Carbon) {
            $builder->where('created_at', '>=', $dateFrom->startOfDay());
        }

        $dateUntil = $this->parseDate($filters->dateUntil);

        if ($dateUntil instanceof Carbon) {
            $builder->where('created_at', '<=', $dateUntil->endOfDay());
        }

        if ($filters->search !== null) {
            $search = $filters->search;
            $like = '%' . $search . '%';

            $ids = VersionIdentity::searchKeys($search);

            $builder->where(static function (Builder $query) use ($like, $ids): void {
                $query
                    ->where('description', 'like', $like)
                    ->orWhere('event', 'like', $like)
                    ->orWhere('subject_type', 'like', $like)
                    ->orWhere('log_name', 'like', $like);

                // Поиск по properties (JSON) — только по флагу: на больших
                // таблицах LIKE по JSON даёт seq scan.
                if (MoonTrailConfig::searchInJson()) {
                    $query->orWhere('properties', 'like', $like);
                }

                foreach ($ids as $id) {
                    $query->orWhere(static fn (Builder $exact): Builder => ExactReadPredicate::where($exact, 'subject_id', $id));
                    $query->orWhere(static fn (Builder $exact): Builder => ExactReadPredicate::where($exact, 'causer_id', $id));
                }
            });
        }

        return $builder;
    }

    /**
     * Drops logs listed in moontrail.isolated_log_names.
     *
     * @template TModel of Model
     *
     * @param Builder<TModel> $builder
     * @return Builder<TModel>
     */
    public function excludeIsolated(Builder $builder): Builder
    {
        $names = MoonTrailConfig::isolatedLogNames();

        if ($names !== []) {
            $builder->whereNotIn('log_name', $names);
        }

        return $builder;
    }

    /**
     * @template TModel of Model
     *
     * @param Builder<TModel> $builder
     */
    private static function hasColumn(Builder $builder, string $column): bool
    {
        // Laravel schema inspection uses the write PDO. Keep legacy-column reads
        // on that same PDO rather than assuming replica schemas are synchronized.
        $builder->getQuery()->useWritePdo();
        $table = $builder->getModel()->getTable();

        return $builder->getModel()->getConnection()->getSchemaBuilder()->hasColumn($table, $column);
    }

    private function visibleLogName(ActivityLogFilterData $filters): ?string
    {
        if ($filters->logName === null) {
            return null;
        }

        if ($filters->lockedLog) {
            return $filters->logName;
        }

        if (in_array($filters->logName, MoonTrailConfig::isolatedLogNames(), true)) {
            return null;
        }

        return $filters->logName;
    }

    private function parseDate(?string $raw): ?Carbon
    {
        if ($raw === null) {
            return null;
        }

        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $raw);

            if (! $parsed instanceof Carbon || $parsed->format('Y-m-d') !== $raw) {
                return null;
            }

            return $parsed;
        } catch (Throwable) {
            return null;
        }
    }
}
