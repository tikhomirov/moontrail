<?php

declare(strict_types=1);

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use MoonShine\MoonTrail\Activity\DatabaseActivityQuery;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Contracts\ActivityRecordContract;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Support\ActivityLogFilterOptions;
use MoonShine\MoonTrail\Support\FlexibleCache;
use MoonShine\MoonTrail\Support\MoonTrailConfig;

function makeCountingQuery(): object
{
    return new class implements ActivityQueryContract
    {
        public int $distinctCalls = 0;

        public function paginate(array $filters): LengthAwarePaginator
        {
            return new LengthAwarePaginator([], 0, 20, 1);
        }

        public function find(int|string $id): ?ActivityRecordContract
        {
            return null;
        }

        public function stats(): array
        {
            return ['total' => 0, 'created' => 0, 'updated' => 0, 'deleted' => 0, 'other' => 0];
        }

        public function modelClass(): string
        {
            return MoonTrailActivity::class;
        }

        public function distinctValues(string $column, ?string $logName = null): array
        {
            $this->distinctCalls++;

            return ['alpha', 'beta'];
        }
    };
}

beforeEach(function (): void {
    Cache::flush();
});

it('ignores legacy unscoped distinct cache keys for a custom query', function (): void {
    config()->set('moontrail.filter_options.strategy', 'database_distinct');
    config()->set('moontrail.filter_options.cache.enabled', true);
    config()->set('moontrail.filter_options.cache.ttl', 600);
    config()->set('moontrail.filter_options.cache.stale_ttl', 7200);

    $key = sprintf(
        'moontrail.filter_options.%s.%s.log_name.all',
        MoonTrailConfig::activityDriver(),
        md5(MoonTrailActivity::class),
    );
    Cache::put($key, ['seeded']);

    $query = makeCountingQuery();
    app()->instance(ActivityQueryContract::class, $query);
    app()->forgetInstance(ActivityLogFilterOptions::class);

    $options = app(ActivityLogFilterOptions::class);

    expect($options->logNames())->toBe(['alpha' => 'alpha', 'beta' => 'beta'])
        ->and($query->distinctCalls)->toBe(1);
});

it('computes the full miss once and keeps the fresh window silent', function (): void {
    $calls = 0;
    $key = 'moontrail:test:lock-coordination';

    $value = FlexibleCache::rememberWithLock($key, 30, 300, function () use (&$calls): array {
        $calls++;

        return ['x', 'y'];
    });

    expect($value)->toBe(['x', 'y'])
        ->and($calls)->toBe(1);

    FlexibleCache::rememberWithLock($key, 30, 300, function () use (&$calls): array {
        $calls++;

        return ['other'];
    });

    expect($calls)->toBe(1);
});

it('ignores a legacy bare cache value rather than treating it as a valid envelope', function (): void {
    $calls = 0;
    $key = 'moontrail:test:seeded';

    Cache::flush();
    Cache::put($key, ['seeded']);

    $value = FlexibleCache::rememberWithLock($key, 30, 300, function () use (&$calls): array {
        $calls++;

        return ['computed'];
    });

    expect($value)->toBe(['computed'])
        ->and($calls)->toBe(1);
});

it('reads filter stale ttl from config with the default', function (): void {
    config()->set('moontrail.filter_options.cache.stale_ttl', 14400);
    expect(MoonTrailConfig::filterCacheStaleTtl())->toBe(14400);

    config()->set('moontrail.filter_options.cache.stale_ttl');
    expect(MoonTrailConfig::filterCacheStaleTtl())->toBe(86400);
});

it('does not keep a shared distinct probe for untrusted in-memory storage', function (): void {
    Cache::flush();

    $databaseQuery = new DatabaseActivityQuery;
    $table = (new MoonTrailActivity)->getTable();
    $databaseQuery->distinctValues('log_name');

    expect(Cache::get('moontrail:distinct-probe:' . md5($table)))->toBeNull();
});
