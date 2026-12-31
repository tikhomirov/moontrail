<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Activity;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator as PaginationPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator as BaseLengthAwarePaginator;
use Illuminate\Support\Facades\Log;
use MoonShine\MoonTrail\Contracts\ActivityRecordContract;
use MoonShine\MoonTrail\Contracts\ScopedActivityQueryContract;
use MoonShine\MoonTrail\Exceptions\QueryGuardStateException;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Support\ActivityCacheScope;
use MoonShine\MoonTrail\Support\ActivityLogFilterData;
use MoonShine\MoonTrail\Support\ActivityLogQuery;
use MoonShine\MoonTrail\Support\ActivityStatsSummary;
use MoonShine\MoonTrail\Support\MoonTrailConfig;
use MoonShine\MoonTrail\Support\QueryGuard;
use Throwable;

/**
 * @implements ScopedActivityQueryContract<MoonTrailActivity>
 */
final class DatabaseActivityQuery implements ScopedActivityQueryContract
{
    /**
     * @param array<string, mixed> $filters
     * @return LengthAwarePaginator<int, MoonTrailActivity>|PaginationPaginator<int, MoonTrailActivity>
     */
    public function paginate(array $filters): LengthAwarePaginator|PaginationPaginator
    {
        $filterData = ActivityLogFilterData::fromArray($filters);
        $perPage = MoonTrailConfig::uiPerPage();
        $page = isset($filters['page']) && is_numeric($filters['page']) ? (int) $filters['page'] : null;

        $resolvedPage = $page ?? BaseLengthAwarePaginator::resolveCurrentPage();

        $items = $this->pageQuery($filterData)
            ->latest('id')
            ->forPage($resolvedPage, $perPage)
            ->get();

        $total = $this->resolveTotal($filterData);

        if ($total === null) {
            // count не удался (timeout/ошибка БД) — деградация: simplePaginate без total.
            return $this->pageQuery($filterData)
                ->latest('id')
                ->simplePaginate($perPage, ['*'], 'page', $page);
        }

        return new BaseLengthAwarePaginator(
            $items,
            $total,
            $perPage,
            $page,
            ['path' => BaseLengthAwarePaginator::resolveCurrentPath()],
        );
    }

    public function find(int|string $id): ?ActivityRecordContract
    {
        $activity = MoonTrailActivity::query()->find($id);

        return $activity instanceof MoonTrailActivity ? new DatabaseActivityAdapter($activity) : null;
    }

    public function stats(): array
    {
        $model = new MoonTrailActivity;

        if (! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
            return ['total' => 0, 'created' => 0, 'updated' => 0, 'deleted' => 0, 'other' => 0];
        }

        if (! MoonTrailConfig::statsCacheEnabled()) {
            return $this->computeStats() ?? [];
        }

        $stats = ActivityCacheScope::remember(
            static fn (): Model => new MoonTrailActivity, self::class, 'stats', [],
            MoonTrailConfig::statsCacheFreshTtl(),
            MoonTrailConfig::statsCacheStaleTtl(),
            fn (): ?array => $this->computeStats(),
        );

        /** @var array{total: int, created: int, updated: int, deleted: int, other: int}|null $stats */
        if ($stats === null) {
            return [];
        }

        return $stats;
    }

    public function modelClass(): string
    {
        return MoonTrailActivity::class;
    }

    public function distinctValues(string $column, ?string $logName = null): array
    {
        if (! in_array($column, ['log_name', 'event', 'subject_type', 'causer_type'], true)) {
            return [];
        }

        $query = MoonTrailActivity::query();
        $table = $query->getModel()->getTable();
        $this->warnDistinctValuesIfLarge($query->getModel(), $column);

        if (is_string($logName) && $logName !== '') {
            $query->where('log_name', $logName);
        }

        if ($column === 'subject_type') {
            $query->getQuery()->useWritePdo();
        }
        $actual = $query->distinct()->whereNotNull($column)->toBase();
        /** @var list<string> $values */
        $values = QueryGuard::withStatementTimeout($actual, static fn ($guarded): array => $guarded->pluck($column)
            ->filter(static fn (mixed $value): bool => is_string($value) && $value !== '')
            ->values()
            ->all());

        if ($column === 'subject_type' && $query->getModel()->getConnection()->getSchemaBuilder()->hasColumn($table, 'model_type')) {
            $legacyQuery = MoonTrailActivity::query();
            $legacyQuery->getQuery()->useWritePdo();

            if (is_string($logName) && $logName !== '') {
                $legacyQuery->where('log_name', $logName);
            }

            $actualLegacy = $legacyQuery->distinct()->whereNotNull('model_type')->toBase();
            /** @var list<string> $legacy */
            $legacy = QueryGuard::withStatementTimeout($actualLegacy, static fn ($guarded): array => $guarded->pluck('model_type')
                ->filter(static fn (mixed $value): bool => is_string($value) && $value !== '')
                ->values()
                ->all());

            $values = array_values(array_unique(array_merge($values, $legacy)));
        }

        return $values;
    }

    /**
     * Отфильтрованный запрос активностей с eager loading субъекта и автора.
     *
     * @return Builder<MoonTrailActivity>
     */
    private function pageQuery(ActivityLogFilterData $filterData): Builder
    {
        return (new ActivityLogQuery)->apply(MoonTrailActivity::query(), $filterData)->with(['subject', 'causer']);
    }

    /**
     * Счётчик отфильтрованных записей (без orderBy и forPage) с кэшированием.
     * null — счётчик не удался, вызывающий код деградирует до simplePaginate.
     */
    private function resolveTotal(ActivityLogFilterData $filterData): ?int
    {
        if (! MoonTrailConfig::countCacheEnabled()) {
            return $this->computeCount($filterData);
        }

        /**
         * Redis хранит числовые значения без сериализации и возвращает их
         * строкой (RedisStore::unserialize не приводит тип) — нормализуем.
         *
         * @var int|string|null $total
         */
        $total = ActivityCacheScope::remember(
            static fn (): Model => new MoonTrailActivity, self::class, 'count', ['filters' => $filterData->toArray(), 'locked_log' => $filterData->lockedLog],
            MoonTrailConfig::countCacheFreshTtl(),
            MoonTrailConfig::countCacheStaleTtl(),
            fn (): ?int => $this->computeCount($filterData),
        );

        return $total === null ? null : (int) $total;
    }

    /**
     * Тяжёлый COUNT по отфильтрованному запросу. null при неудаче (timeout/ошибка БД).
     */
    private function computeCount(ActivityLogFilterData $filterData): ?int
    {
        try {
            $query = (new ActivityLogQuery)->apply(MoonTrailActivity::query(), $filterData);
            $actual = $query->toBase();

            return QueryGuard::withStatementTimeout($actual, static fn ($guarded): int => $guarded->count());
        } catch (QueryGuardStateException $failure) {
            throw $failure;
        } catch (Throwable $e) {
            Log::warning('MoonTrail activity count query failed; falling back to simple pagination.', [
                'table'     => (new MoonTrailActivity)->getTable(),
                'exception' => $e::class,
            ]);

            return null;
        }
    }

    /**
     * Тяжёлый GROUP BY по всей таблице активностей. null при неудаче
     * (timeout/ошибка БД) — UI скрывает KPI-карточки.
     *
     * @return array{total: int, created: int, updated: int, deleted: int, other: int}|null
     */
    private function computeStats(): ?array
    {
        try {
            $query = (new ActivityLogQuery)->excludeIsolated(MoonTrailActivity::query());
            $actual = $query->selectRaw('event, count(*) as cnt')->groupBy('event')->toBase();
            /** @var array<string, int> $eventCounts */
            $eventCounts = QueryGuard::withStatementTimeout($actual, static fn ($guarded): array => $guarded->pluck('cnt', 'event')->all());
        } catch (QueryGuardStateException $failure) {
            throw $failure;
        } catch (Throwable $e) {
            Log::warning('MoonTrail stats query failed; KPI cards are hidden.', [
                'table'     => (new MoonTrailActivity)->getTable(),
                'exception' => $e::class,
            ]);

            return null;
        }

        return ActivityStatsSummary::fromEventCounts($eventCounts);
    }

    private function warnDistinctValuesIfLarge(Model $model, string $column): void
    {
        if (! MoonTrailConfig::filterWarnOnExpensiveQueries()) {
            return;
        }

        $threshold = MoonTrailConfig::filterWarnThreshold();

        if ($threshold <= 0) {
            return;
        }

        // A bounded subquery counts at most threshold+1 rows, on the actual builder connection.
        ActivityCacheScope::remember(
            static fn (): Model => new MoonTrailActivity, self::class, 'distinct-probe', ['column' => $column, 'threshold' => $threshold], 86400, 86400,
            static function () use ($model, $column, $threshold): ?int {
                try {
                    $source = $model->newQuery()->select('id')->limit($threshold + 1)->toBase();
                    $query = $source->newQuery()->fromSub($source, 'moontrail_probe');

                    if ($source->useWritePdo) {
                        $query->useWritePdo();
                    }
                    $count = QueryGuard::withStatementTimeout($query, static fn ($guarded): int => $guarded->count());

                    if ($count > $threshold) {
                        Log::warning('MoonTrail distinctValues() may be expensive on large activity table.', [
                            'table' => $model->getTable(), 'column' => $column, 'threshold' => $threshold, 'sample_count' => $count,
                        ]);
                    }

                    return $count;
                } catch (QueryGuardStateException $failure) {
                    throw $failure;
                } catch (Throwable) {
                    return null;
                }
            },
        );
    }
}
