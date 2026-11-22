<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Activity;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Contracts\ActivityRecordContract;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Support\ActivityLogFilterData;
use MoonShine\MoonTrail\Support\ActivityLogQuery;
use MoonShine\MoonTrail\Support\MoonTrailConfig;

/**
 * @implements ActivityQueryContract<MoonTrailActivity>
 */
final class DatabaseActivityQuery implements ActivityQueryContract
{
    /**
     * @param array<string, mixed> $filters
     * @return LengthAwarePaginator<int, MoonTrailActivity>
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $filterData = ActivityLogFilterData::fromArray($filters);
        $perPage = MoonTrailConfig::uiPerPage();
        $page = isset($filters['page']) && is_numeric($filters['page']) ? (int) $filters['page'] : null;

        return (new ActivityLogQuery)->apply(MoonTrailActivity::query(), $filterData)
            ->with(['subject', 'causer'])
            ->latest('id')
            ->paginate($perPage, ['*'], 'page', $page);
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

        /** @var array<string, int> $eventCounts */
        $eventCounts = (new ActivityLogQuery)->excludeIsolated(MoonTrailActivity::query())
            ->selectRaw('event, count(*) as cnt')
            ->groupBy('event')
            ->pluck('cnt', 'event')
            ->all();

        $created = (int) ($eventCounts['created'] ?? 0);
        $updated = (int) ($eventCounts['updated'] ?? 0);
        $deleted = (int) ($eventCounts['deleted'] ?? 0);
        $total = array_sum($eventCounts);

        return [
            'total'   => $total,
            'created' => $created,
            'updated' => $updated,
            'deleted' => $deleted,
            'other'   => max(0, $total - $created - $updated - $deleted),
        ];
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
        $values = $query
            ->distinct()
            ->whereNotNull($column)
            ->pluck($column)
            ->filter(static fn (mixed $value): bool => is_string($value) && $value !== '')
            ->values()
            ->all();

        if ($column === 'subject_type' && Schema::hasColumn($table, 'model_type')) {
            $legacyQuery = MoonTrailActivity::query();

            if (is_string($logName) && $logName !== '') {
                $legacyQuery->where('log_name', $logName);
            }

            /** @var list<string> $legacy */
            $legacy = $legacyQuery
                ->distinct()
                ->whereNotNull('model_type')
                ->pluck('model_type')
                ->filter(static fn (mixed $value): bool => is_string($value) && $value !== '')
                ->values()
                ->all();
            $values = array_values(array_unique(array_merge($values, $legacy)));
        }

        return $values;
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

        $probeCount = $model::query()->limit($threshold + 1)->count();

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
