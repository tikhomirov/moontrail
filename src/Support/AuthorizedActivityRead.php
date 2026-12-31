<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Contracts\Pagination\Paginator as PaginationPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use MoonShine\MoonTrail\Versioning\VersionIdentity;
use Throwable;

/**
 * Request-local read view. Each operation clones the authorized base; no shared cache or raw adapter.
 * Never keep this object across requests/actors.
 */
final class AuthorizedActivityRead
{
    /** @param Builder<Model>|null $base */
    public function __construct(private readonly ?Builder $base, private bool $available, private readonly ?string $lockedLog = null) {}

    public function isAvailable(): bool
    {
        return $this->available;
    }

    /** @return Builder<Model>|null */
    public function builder(?ActivityLogFilterData $filters = null): ?Builder
    {
        if (! $this->base instanceof Builder) {
            return null;
        }

        $builder = clone $this->base;
        $builder->select([$builder->getModel()->getKeyName(), 'subject_type', 'subject_id', 'created_at']);

        foreach (['event' => SafeAuditLabels::events(), 'log_name' => SafeAuditLabels::logs()] as $column => $labels) {
            $expression = ExactReadPredicate::expression($builder->getModel()->getConnection()->getDriverName(), $column);
            /** @var literal-string $column Fixed allowlist */
            $builder->selectRaw('CASE WHEN ' . $expression . ' IN (' . self::placeholders($builder, count($labels)) . ') THEN ' . $column . ' ELSE NULL END AS ' . $column, $labels);
        }

        if ($filters instanceof ActivityLogFilterData) {
            foreach (['log_name' => $filters->logName, 'event' => $filters->event, 'subject_type' => $filters->subjectType, 'subject_id' => $filters->subjectId] as $column => $value) {
                if ($value !== null) {
                    if (($column === 'event' && SafeAuditLabels::event($value) === null)
                        || ($column === 'log_name' && SafeAuditLabels::log($value) === null && $value !== $this->lockedLog)) {
                        $builder->whereRaw('1 = 0');
                        continue;
                    }
                    ExactReadPredicate::where($builder, $column, $value);
                }
            }

            // Do not support filter values whose provenance/presentation isn't authorized.
            if ($filters->causerType !== null || $filters->causerId !== null) {
                $builder->whereRaw('1 = 0');
            }

            foreach (['>=' => $filters->dateFrom, '<=' => $filters->dateUntil] as $operator => $date) {
                if ($date !== null) {
                    try {
                        $parsed = Carbon::createFromFormat('Y-m-d', $date);

                        if ($parsed instanceof Carbon && $parsed->format('Y-m-d') === $date) {
                            $builder->where('created_at', $operator, $operator === '>=' ? $parsed->startOfDay() : $parsed->endOfDay());
                        }
                    } catch (Throwable) {
                        // Malformed date does not change the authorized scope.
                    }
                }
            }

            if ($filters->search !== null) {
                $like = '%' . $filters->search . '%';
                $ids = VersionIdentity::searchKeys($filters->search);
                $labelMatches = [];

                foreach (['event' => SafeAuditLabels::events(), 'log_name' => SafeAuditLabels::logs()] as $column => $labels) {
                    foreach ($labels as $label) {
                        if (mb_stripos($label, $filters->search) !== false && count($labelMatches) < 10) {
                            $labelMatches[] = [$column, $label];
                        }
                    }
                }
                $builder->where(static function (Builder $search) use ($like, $ids, $labelMatches): void {
                    $search->where('subject_type', 'like', $like);

                    foreach ($labelMatches as [$column, $label]) {
                        $search->orWhere(static fn (Builder $exact): Builder => ExactReadPredicate::where($exact, $column, $label));
                    }

                    foreach ($ids as $id) {
                        $search->orWhere(static fn (Builder $exact): Builder => ExactReadPredicate::where($exact, 'subject_id', $id));
                    }
                });
            }
        }

        return $builder;
    }

    /** @return LengthAwarePaginator<int, Model>|PaginationPaginator<int, Model> */
    public function paginate(ActivityLogFilterData $filters, ?int $page = null): LengthAwarePaginator|PaginationPaginator
    {
        $page = max(1, $page ?? LengthAwarePaginator::resolveCurrentPage());
        $perPage = MoonTrailConfig::uiPerPage();
        $builder = $this->builder($filters);

        if ($builder instanceof Builder) {
            $builder->latest($builder->getModel()->getKeyName());

            try {
                return (clone $builder)->paginate($perPage, page: $page);
            } catch (Throwable) {
                try {
                    return (clone $builder)->simplePaginate($perPage, page: $page);
                } catch (Throwable) {
                    $this->available = false;
                }
            }
        }

        return new LengthAwarePaginator([], 0, $perPage, $page, ['path' => LengthAwarePaginator::resolveCurrentPath()]);
    }

    /** @return array{total:int,created:int,updated:int,deleted:int,other:int}|array{} */
    public function stats(): array
    {
        if (! $this->available) {
            return [];
        }

        if (! $this->base instanceof Builder) {
            return ActivityStatsSummary::fromEventCounts([]);
        }

        try {
            $builder = clone $this->base;
            $counts = [];
            $total = (clone $builder)->count();

            foreach (['created', 'updated', 'deleted'] as $event) {
                $counts[$event] = ExactReadPredicate::where(clone $builder, 'event', $event)->count();
            }
            $counts['other'] = max(0, $total - array_sum($counts));

            return ActivityStatsSummary::fromEventCounts($counts);
        } catch (Throwable) {
            $this->available = false;

            return [];
        }
    }

    /** @return array<string,string> */
    public function options(string $column): array
    {
        if (! $this->available || ! $this->base instanceof Builder || ! in_array($column, ['log_name', 'event', 'subject_type'], true)) {
            return [];
        }

        try {
            $builder = clone $this->base;
            $expression = ExactReadPredicate::expression($builder->getModel()->getConnection()->getDriverName(), $column);

            if ($column === 'event' || $column === 'log_name') {
                $labels = $column === 'event' ? SafeAuditLabels::events() : SafeAuditLabels::logs();
                $builder->whereRaw($expression . ' IN (' . self::placeholders($builder, count($labels)) . ')', $labels);
            }
            $values = $builder->selectRaw($expression . ' AS scoped_value')->distinct()->whereNotNull($column)->pluck('scoped_value');

            $staticKey = match ($column) {
                'log_name'     => 'log_names',
                'event'        => 'events',
                'subject_type' => 'subject_types',
            };
            $static = MoonTrailConfig::filterSource() === 'static' ? MoonTrailConfig::filterStaticValues($staticKey) : null;
            $result = [];

            foreach ($values as $value) {
                if (is_string($value) && $value !== '' && ($static === null || in_array($value, $static, true))) {
                    $result[$value] = $column === 'subject_type' ? class_basename($value) : $value;
                }
            }

            return $result;
        } catch (Throwable) {
            $this->available = false;

            return [];
        }
    }

    /**
     * @param Builder<Model> $builder
     * @return literal-string
     */
    private static function placeholders(Builder $builder, int $count): string
    {
        $parameter = in_array($builder->getModel()->getConnection()->getDriverName(), ['mysql', 'mariadb'], true) ? 'CAST(? AS BINARY)' : '?';

        return implode(', ', array_fill(0, $count, $parameter));
    }
}
