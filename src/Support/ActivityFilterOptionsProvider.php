<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Activity\DatabaseActivityQuery;
use MoonShine\MoonTrail\Activity\SpatieActivityQuery;
use MoonShine\MoonTrail\Contracts\ActivityFilterOptionsContract;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use RuntimeException;

final readonly class ActivityFilterOptionsProvider implements ActivityFilterOptionsContract
{
    /**
     * @param ActivityQueryContract<Model> $query
     */
    public function __construct(
        private ActivityQueryContract $query,
        private ?string $logName = null,
    ) {}

    public function scopedTo(string $logName): self
    {
        return new self($this->query, $logName);
    }

    public function logNames(): array
    {
        return $this->resolveValues(staticKey: 'log_names', column: 'log_name');
    }

    public function events(): array
    {
        return $this->resolveValues(staticKey: 'events', column: 'event');
    }

    public function subjectTypes(): array
    {
        return $this->resolveValues(staticKey: 'subject_types', column: 'subject_type');
    }

    public function causerTypes(): array
    {
        return $this->resolveValues(staticKey: 'causer_types', column: 'causer_type');
    }

    /**
     * @return list<string>
     */
    private function resolveValues(string $staticKey, string $column): array
    {
        $strategy = MoonTrailConfig::filterSource();

        if ($strategy === 'static') {
            $values = MoonTrailConfig::filterStaticValues($staticKey);

            return $this->normalizeValues($values);
        }

        if ($strategy !== 'database_distinct') {
            throw new RuntimeException('Unsupported moontrail.filter_options.strategy: ' . $strategy);
        }

        if ($column === '') {
            return [];
        }

        if (! $this->isCacheEnabled() || ! ($this->query instanceof DatabaseActivityQuery || $this->query instanceof SpatieActivityQuery)) {
            /** @var non-empty-string $column */
            return $this->normalizeValues($this->query->distinctValues($column, $this->logName));
        }

        /** @var non-empty-string $column */
        $class = $this->query->modelClass();
        $values = ActivityCacheScope::remember(
            static fn (): Model => new $class, $this->query::class, 'distinct', ['column' => $column, 'log' => $this->logName],
            $this->cacheTtlSeconds(),
            MoonTrailConfig::filterCacheStaleTtl(),
            fn (): array => $this->normalizeValues($this->query->distinctValues($column, $this->logName)),
        );

        return $values ?? [];
    }

    /**
     * @param array<mixed> $values
     * @return list<string>
     */
    private function normalizeValues(array $values): array
    {
        $normalized = [];

        foreach ($values as $value) {
            if (! is_string($value)) {
                continue;
            }

            if ($value === '') {
                continue;
            }
            $normalized[] = $value;
        }

        /** @var list<string> $unique */
        $unique = array_values(array_unique($normalized));

        return $unique;
    }

    private function isCacheEnabled(): bool
    {
        return MoonTrailConfig::filterCacheEnabled();
    }

    private function cacheTtlSeconds(): int
    {
        return MoonTrailConfig::filterCacheTtl();
    }
}
