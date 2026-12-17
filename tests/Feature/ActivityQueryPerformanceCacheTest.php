<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use MoonShine\MoonTrail\Activity\DatabaseActivityQuery;
use MoonShine\MoonTrail\Activity\SpatieActivityQuery;
use MoonShine\MoonTrail\Support\MoonTrailConfig;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use Spatie\Activitylog\Models\Activity;

/**
 * Заполняет activity_log тремя событиями created.
 */
function createActivitiesForCacheTests(TestPost $post): void
{
    Activity::query()->create([
        'log_name'     => 'default',
        'description'  => 'Created Post A',
        'subject_type' => $post->getMorphClass(),
        'subject_id'   => $post->getKey(),
        'event'        => 'created',
        'properties'   => ['attributes' => ['name' => 'Post A']],
    ]);

    Activity::query()->create([
        'log_name'     => 'default',
        'description'  => 'Created Post B',
        'subject_type' => $post->getMorphClass(),
        'subject_id'   => $post->getKey(),
        'event'        => 'created',
        'properties'   => ['attributes' => ['name' => 'Post B']],
    ]);

    Activity::query()->create([
        'log_name'     => 'default',
        'description'  => 'Deleted Post A',
        'subject_type' => $post->getMorphClass(),
        'subject_id'   => $post->getKey(),
        'event'        => 'deleted',
        'properties'   => [],
    ]);
}

/**
 * Роняет aggregate-SELECT (count без LIMIT, с фильтрами и без whereIn):
 * как сбой тяжёлого счётчика при срабатывании statement_timeout. Выдача
 * страниц (LIMIT) и eager-load morphTo (WHERE id IN или без фильтров)
 * остаются рабочими.
 *
 * @param Closure() : void $assertions
 */
function failUnlimitedCountSelects(Closure $assertions): void
{
    Activity::addGlobalScope('test_fail_unlimited', static function ($builder): void {
        if (! ($GLOBALS['moontrail_fail_count'] ?? false)) {
            return;
        }

        $query = $builder->getQuery();

        $hasWhereIn = collect($query->wheres)->contains(
            static fn (array $where): bool => ($where['type'] ?? '') === 'In',
        );

        if ($query->limit === null && $query->wheres !== [] && ! $hasWhereIn) {
            throw new RuntimeException('Simulated count failure');
        }
    });

    $GLOBALS['moontrail_fail_count'] = true;

    try {
        $assertions();
    } finally {
        $GLOBALS['moontrail_fail_count'] = false;
    }
}

beforeEach(function (): void {
    Cache::flush();
});

// ─── stats cache ───────────────────────────────────────────────────────────

it('caches stats so the second call does not run SQL', function (): void {
    $post = TestPost::query()->create(['name' => 'A']);
    createActivitiesForCacheTests($post);

    $sqls = [];
    DB::listen(static function (QueryExecuted $executed) use (&$sqls): void {
        $sqls[] = mb_strtolower($executed->sql);
    });

    $query = new SpatieActivityQuery;

    $first = $query->stats();
    $sqlsAfterFirst = count($sqls);
    $second = $query->stats();
    $sqlsAfterSecond = count($sqls);

    expect($first['total'])->toBeGreaterThanOrEqual(3)
        ->and($second)->toBe($first)
        ->and($sqlsAfterFirst)->toBeGreaterThan(0)
        ->and($sqlsAfterSecond)->toBe($sqlsAfterFirst);
});

it('hides kpi stats and logs a warning when the aggregate fails', function (): void {
    Log::spy();

    $post = TestPost::query()->create(['name' => 'A']);
    createActivitiesForCacheTests($post);

    // Таблица «сломана» — как срабатывание statement_timeout на проде.
    Schema::drop('activity_log');

    expect((new SpatieActivityQuery)->stats())->toBe([]);

    Log::shouldHaveReceived('warning')->atLeast()->once();
});

it('does not cache a failed stats result', function (): void {
    $post = TestPost::query()->create(['name' => 'A']);
    createActivitiesForCacheTests($post);

    Schema::drop('activity_log');

    expect((new SpatieActivityQuery)->stats())->toBe([]);

    $statsKey = sprintf(
        'moontrail:stats:%s:%s:%s',
        MoonTrailConfig::activityDriver(),
        md5((new SpatieActivityQuery)->modelClass()),
        md5((string) json_encode(MoonTrailConfig::isolatedLogNames())),
    );

    // Значение в кэше не является успешно вычисленным массивом.
    expect(Cache::get($statsKey))->toBeNull();
});

it('skips stats cache when disabled', function (): void {
    config()->set('moontrail.ui.stats_cache.enabled', false);

    $post = TestPost::query()->create(['name' => 'A']);
    createActivitiesForCacheTests($post);

    $calls = 0;
    $query = new SpatieActivityQuery;

    $sqls = [];
    DB::listen(static function (QueryExecuted $executed) use (&$calls): void {
        $calls++;
    });

    $query->stats();
    $afterFirst = $calls;
    $query->stats();

    expect($afterFirst)->toBeGreaterThan(0)
        ->and($calls)->toBeGreaterThan($afterFirst);
});

// ─── count cache ───────────────────────────────────────────────────────────

it('caches the pagination count so the second page does not run count(*)', function (): void {
    $post = TestPost::query()->create(['name' => 'A']);
    createActivitiesForCacheTests($post);

    $countQueries = 0;
    DB::listen(static function (QueryExecuted $executed) use (&$countQueries): void {
        if (str_contains(mb_strtolower($executed->sql), 'count(')) {
            $countQueries++;
        }
    });

    $query = new SpatieActivityQuery;

    $first = $query->paginate(['event' => 'created']);
    $countAfterFirst = $countQueries;
    $second = $query->paginate(['event' => 'created']);
    $countAfterSecond = $countQueries;

    expect($first)->toBeInstanceOf(LengthAwarePaginator::class)
        ->and($second->total())->toBe($first->total())
        ->and($countAfterFirst)->toBe(1)
        ->and($countAfterSecond)->toBe($countAfterFirst);
});

it('accepts a string total from plain-numeric cache backends', function (): void {
    // RedisStore хранит числа без сериализации и возвращает их строкой —
    // resolveTotal должен нормализовать тип, а не падать с TypeError.
    $post = TestPost::query()->create(['name' => 'A']);
    createActivitiesForCacheTests($post);

    $query = new SpatieActivityQuery;
    $filterData = \MoonShine\MoonTrail\Support\ActivityLogFilterData::fromArray(['event' => 'created']);
    $keyData = $filterData->toArray();
    $keyData['locked_log'] = $filterData->lockedLog;
    $countKey = sprintf(
        'moontrail:count:%s:%s:%s',
        \MoonShine\MoonTrail\Support\MoonTrailConfig::activityDriver(),
        md5($query->modelClass()),
        md5((string) json_encode($keyData)),
    );

    Cache::put($countKey, '3');

    $paginator = $query->paginate(['event' => 'created']);

    expect($paginator)->toBeInstanceOf(LengthAwarePaginator::class)
        ->and($paginator->total())->toBeInt()
        ->and($paginator->total())->toBe(3);
});

it('degrades to simple pagination when count fails', function (): void {
    Log::spy();

    $post = TestPost::query()->create(['name' => 'A']);
    createActivitiesForCacheTests($post);

    $paginator = null;

    failUnlimitedCountSelects(static function () use (&$paginator): void {
        $paginator = (new SpatieActivityQuery)->paginate(['event' => 'created']);
    });

    expect($paginator)->toBeInstanceOf(Paginator::class)
        ->and($paginator)->not->toBeInstanceOf(LengthAwarePaginator::class)
        ->and($paginator->items())->not->toBeEmpty();

    Log::shouldHaveReceived('warning')->atLeast()->once();
});

it('keeps length-aware pagination when count cache is disabled but count works', function (): void {
    config()->set('moontrail.ui.count_cache.enabled', false);

    $post = TestPost::query()->create(['name' => 'A']);
    createActivitiesForCacheTests($post);

    expect((new SpatieActivityQuery)->paginate(['event' => 'created']))->toBeInstanceOf(LengthAwarePaginator::class);
});

it('caches count for the native database query as well', function (): void {
    config()->set('moontrail.activity_logger', 'database');
    config()->set('moontrail.activity_model', \MoonShine\MoonTrail\Models\MoonTrailActivity::class);

    // Пересоздаём биндинг под драйвер database.
    app()->forgetInstance(\MoonShine\MoonTrail\Contracts\ActivityQueryContract::class);
    app()->bind(\MoonShine\MoonTrail\Contracts\ActivityQueryContract::class, DatabaseActivityQuery::class);

    $post = TestPost::query()->create(['name' => 'A']);
    createActivitiesForCacheTests($post);

    $countQueries = 0;
    DB::listen(static function (QueryExecuted $executed) use (&$countQueries): void {
        if (str_contains(mb_strtolower($executed->sql), 'count(')) {
            $countQueries++;
        }
    });

    $query = new DatabaseActivityQuery;

    $query->paginate(['event' => 'created']);
    $countAfterFirst = $countQueries;
    $query->paginate(['event' => 'created']);

    expect($countAfterFirst)->toBe(1)
        ->and($countQueries)->toBe($countAfterFirst);
});

// ─── search without JSON ───────────────────────────────────────────────────

it('excludes properties from search when search_in_json is false', function (): void {
    config()->set('moontrail.ui.search_in_json', false);

    $filterData = \MoonShine\MoonTrail\Support\ActivityLogFilterData::fromArray(['search' => 'Post']);

    $sql = mb_strtolower((new \MoonShine\MoonTrail\Support\ActivityLogQuery)->apply(\Spatie\Activitylog\Models\Activity::query(), $filterData)->toSql());

    expect($sql)->toContain('description')
        ->and($sql)->not->toContain('properties');
});

it('includes properties in search when search_in_json is true', function (): void {
    config()->set('moontrail.ui.search_in_json', true);

    $filterData = \MoonShine\MoonTrail\Support\ActivityLogFilterData::fromArray(['search' => 'Post']);

    $sql = mb_strtolower((new \MoonShine\MoonTrail\Support\ActivityLogQuery)->apply(\Spatie\Activitylog\Models\Activity::query(), $filterData)->toSql());

    expect($sql)->toContain('properties');
});
