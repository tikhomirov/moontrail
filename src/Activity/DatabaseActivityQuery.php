<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Activity;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator as PaginationPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator as BaseLengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Contracts\ActivityRecordContract;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Support\ActivityLogFilterData;
use MoonShine\MoonTrail\Support\ActivityLogQuery;
use MoonShine\MoonTrail\Support\ActivityStatsSummary;
use MoonShine\MoonTrail\Support\FlexibleCache;
use MoonShine\MoonTrail\Support\MoonTrailConfig;
use MoonShine\MoonTrail\Support\QueryGuard;
use Throwable;

/**
 * @implements ActivityQueryContract<MoonTrailActivity>
 */
final class DatabaseActivityQuery implements ActivityQueryContract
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
        $activity = MoonTrailActivity::query()->with(['subject', 'causer'])->find($id);

        return $activity instanceof MoonTrailActivity ? new DatabaseActivityAdapter($activity) : null;
    }

    public function stats(): array
    {
        $table = (new MoonTrailActivity)->getTable();

        if (! Schema::hasTable($table)) {
            return ['total' => 0, 'created' => 0, 'updated' => 0, 'deleted' => 0, 'other' => 0];
        }

        if (! MoonTrailConfig::statsCacheEnabled()) {
            return $this->computeStats() ?? [];
        }

        $stats = FlexibleCache::remember(
            $this->statsCacheKey(),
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

        /** @var list<string> $values */
        $values = QueryGuard::withStatementTimeout(static fn (): array => $query
            ->distinct()
            ->whereNotNull($column)
            ->pluck($column)
            ->filter(static fn (mixed $value): bool => is_string($value) && $value !== '')
            ->values()
            ->all());

        if ($column === 'subject_type' && Schema::hasColumn($table, 'model_type')) {
            $legacyQuery = MoonTrailActivity::query();

            if (is_string($logName) && $logName !== '') {
                $legacyQuery->where('log_name', $logName);
            }

            /** @var list<string> $legacy */
            $legacy = QueryGuard::withStatementTimeout(static fn (): array => $legacyQuery
                ->distinct()
                ->whereNotNull('model_type')
                ->pluck('model_type')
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
        $total = FlexibleCache::remember(
            $this->countCacheKey($filterData),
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
            $raw = QueryGuard::withStatementTimeout(
                fn (): int => (new ActivityLogQuery)->apply(MoonTrailActivity::query(), $filterData)->count(),
            );

            return is_numeric($raw) ? (int) $raw : 0;
        } catch (Throwable $e) {
            Log::warning('MoonTrail activity count query failed; falling back to simple pagination.', [
                'table'     => (new MoonTrailActivity)->getTable(),
                'exception' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Ключ кэша счётчика: меняется вместе с фильтрами (кроме page).
     */
    private function countCacheKey(ActivityLogFilterData $filterData): string
    {
        $keyData = $filterData->toArray();
        $keyData['locked_log'] = $filterData->lockedLog;

        return sprintf(
            'moontrail:count:%s:%s:%s',
            MoonTrailConfig::activityDriver(),
            md5($this->modelClass()),
            md5((string) json_encode($keyData)),
        );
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
            /** @var array<string, int> $eventCounts */
            $eventCounts = QueryGuard::withStatementTimeout(
                fn (): array => (new ActivityLogQuery)->excludeIsolated(MoonTrailActivity::query())
                    ->selectRaw('event, count(*) as cnt')
                    ->groupBy('event')
                    ->pluck('cnt', 'event')
                    ->all(),
            );
        } catch (Throwable $e) {
            Log::warning('MoonTrail stats query failed; KPI cards are hidden.', [
                'table'     => (new MoonTrailActivity)->getTable(),
                'exception' => $e->getMessage(),
            ]);

            return null;
        }

        return ActivityStatsSummary::fromEventCounts($eventCounts);
    }

    /**
     * Ключ кэша stats: меняется при смене драйвера, модели и изолированных журналов.
     */
    private function statsCacheKey(): string
    {
        return sprintf(
            'moontrail:stats:%s:%s:%s',
            MoonTrailConfig::activityDriver(),
            md5($this->modelClass()),
            md5((string) json_encode(MoonTrailConfig::isolatedLogNames())),
        );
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

        static $warned = [];
        $table = $model->getTable();
        $key = $table . ':' . $column;

        if (isset($warned[$key])) {
            return;
        }

        // Проба дорогая на больших таблицах — не чаще раза в сутки на таблицу.
        /** @var int $probeCount */
        $probeCount = Cache::remember(
            'moontrail:distinct-probe:' . md5($table),
            86400,
            fn (): int => (int) $model::query()->limit($threshold + 1)->count(),
        );

        if ($probeCount <= $threshold) {
            return;
        }

        $warned[$key] = true;

        Log::warning('MoonTrail distinctValues() may be expensive on large activity table.', [
            'table'        => $table,
            'column'       => $column,
            'threshold'    => $threshold,
            'sample_count' => $probeCount,
        ]);
    }
}
