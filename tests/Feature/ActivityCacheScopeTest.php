<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use MoonShine\MoonTrail\Activity\DatabaseActivityQuery;
use MoonShine\MoonTrail\Activity\SpatieActivityQuery;
use MoonShine\MoonTrail\Contracts\ActivityCacheNamespace;
use MoonShine\MoonTrail\Support\ActivityFilterOptionsProvider;
use MoonShine\MoonTrail\Support\ActivityLogFilterData;
use MoonShine\MoonTrail\Support\ActivityLogQuery;
use MoonShine\MoonTrail\Support\FlexibleCache;
use Spatie\Activitylog\Models\Activity;

it('never returns another physical store aggregate and uses the actual subject schema', function (): void {
    Cache::flush();
    app()->instance(ActivityCacheNamespace::class, new class implements ActivityCacheNamespace
    {
        public function revision(Model $activity): string
        {
            return 'trusted-generation-1';
        }
    });
    $files = [tempnam(sys_get_temp_dir(), 'moontrail-a-'), tempnam(sys_get_temp_dir(), 'moontrail-b-')];

    try {
        foreach ($files as $index => $file) {
            $name = 'cache_scope_' . $index;
            config(['database.connections.' . $name => ['driver' => 'sqlite', 'database' => $file, 'prefix' => $index === 0 ? '' : 'b_']]);
            $db = DB::connection($name);
            $db->getSchemaBuilder()->create('activity_log', static function (Blueprint $table) use ($index): void {
                $table->id();
                $table->string('event');
                $table->string('log_name');
                $table->string('subject_type')->nullable();

                if ($index === 1) {
                    $table->string('model_type')->nullable();
                }
            });
            $db->table('activity_log')->insert(array_fill(0, $index + 1, ['event' => 'created', 'log_name' => 'log-' . $index]));
            config(['activitylog.database_connection' => $name]);
            expect((new SpatieActivityQuery)->stats()['total'])->toBe($index + 1)
                ->and((new SpatieActivityQuery)->stats()['total'])->toBe($index + 1);
        }
        $sql = (new ActivityLogQuery)->apply(Activity::query(), ActivityLogFilterData::fromArray(['subject_type' => 'Canonical']))->toSql();
        expect($sql)->toContain('model_type');
    } finally {
        foreach ($files as $index => $file) {
            DB::purge('cache_scope_' . $index);
            unlink($file);
        }
    }
});

it('recomputes stale data rather than refreshing the old value age', function (): void {
    Cache::flush();
    $calls = 0;
    $compute = static function () use (&$calls): int {
        return ++$calls;
    };
    expect(FlexibleCache::rememberWithLock('scope-stale-red', 1, 120, $compute))->toBe(1);
    $this->travel(2)->seconds();
    FlexibleCache::rememberWithLock('scope-stale-red', 1, 120, $compute);
    expect($calls)->toBe(2);
});

it('warms a proven raw namespace and invalidates on tenant revision and physical store replacement', function (): void {
    Cache::flush();
    $provider = new class implements ActivityCacheNamespace
    {
        public string $value = 'tenant-a:revision-1';

        public function revision(Model $activity): string
        {
            return $this->value;
        }
    };
    app()->instance(ActivityCacheNamespace::class, $provider);
    config(['moontrail.filter_options.cache.enabled' => true]);
    $file = tempnam(sys_get_temp_dir(), 'moontrail-warm-');
    $replacement = tempnam(sys_get_temp_dir(), 'moontrail-replacement-');
    $name = 'cache_scope_warm';
    $previous = config('activitylog.database_connection');
    $previousDefault = DB::getDefaultConnection();
    $prepare = static function (string $path, string $log): void {
        config(['database.connections.cache_scope_warm' => ['driver' => 'sqlite', 'database' => $path, 'prefix' => 'warm_']]);
        DB::purge('cache_scope_warm');
        $db = DB::connection('cache_scope_warm');
        $db->getSchemaBuilder()->create('activity_log', static function (Blueprint $table): void {
            $table->id();
            $table->string('event');
            $table->string('log_name');
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('causer_type')->nullable();
            $table->unsignedBigInteger('causer_id')->nullable();
        });
        $db->table('activity_log')->insert(['event' => 'created', 'log_name' => $log]);
        $db->getSchemaBuilder()->create('moontrail_activity_log', static function (Blueprint $table): void {
            $table->id();
            $table->string('event');
            $table->string('log_name');
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('model_type')->nullable();
            $table->unsignedBigInteger('model_id')->nullable();
            $table->string('causer_type')->nullable();
            $table->unsignedBigInteger('causer_id')->nullable();
        });
        $db->table('moontrail_activity_log')->insert(['event' => 'updated', 'log_name' => $log]);
    };

    try {
        config(['activitylog.database_connection' => $name]);
        $prepare($file, 'tenant-a');
        $query = new SpatieActivityQuery;
        $options = new ActivityFilterOptionsProvider($query);
        $aggregates = 0;
        DB::listen(static function ($event) use (&$aggregates): void {
            if ($event->connectionName === 'cache_scope_warm' && (str_contains(mb_strtolower($event->sql), 'count(') || str_contains(mb_strtolower($event->sql), 'distinct'))) {
                $aggregates++;
            }
        });
        expect($query->stats()['total'])->toBe(1)->and($query->paginate([])->total())->toBe(1)->and($options->logNames())->toBe(['tenant-a']);
        $native = new DatabaseActivityQuery;
        DB::setDefaultConnection($name);
        expect($native->stats()['total'])->toBe(1)->and($native->paginate([])->total())->toBe(1);
        $calls = $aggregates;
        expect($query->stats()['total'])->toBe(1)->and($query->paginate([])->total())->toBe(1)->and($options->logNames())->toBe(['tenant-a'])->and($native->stats()['total'])->toBe(1)->and($native->paginate([])->total())->toBe(1)->and($aggregates)->toBe($calls);
        DB::connection($name)->table('activity_log')->insert(['event' => 'updated', 'log_name' => 'tenant-b']);
        $provider->value = 'tenant-b:revision-2';
        DB::connection($name)->table('moontrail_activity_log')->insert(['event' => 'updated', 'log_name' => 'tenant-b']);
        expect($query->stats()['total'])->toBe(2)->and($query->paginate([])->total())->toBe(2)->and($options->logNames())->toBe(['tenant-a', 'tenant-b'])->and($native->stats()['total'])->toBe(2);
        // Dynamic global scope is only cacheable with an explicitly revised host namespace.
        $tenant = 'tenant-a';
        Activity::addGlobalScope('cache-test-tenant', static function ($builder) use (&$tenant): void {
            $builder->where('log_name', $tenant);
        });
        $provider->value = 'scoped-tenant-a:3';
        expect($query->stats()['total'])->toBe(1)->and($options->logNames())->toBe(['tenant-a']);
        $tenant = 'tenant-b';
        $provider->value = 'scoped-tenant-b:4';
        expect($query->stats()['total'])->toBe(1)->and($options->logNames())->toBe(['tenant-b']);
        $tenant = 'revoked';
        app()->forgetInstance(ActivityCacheNamespace::class);
        expect($query->stats()['total'])->toBe(0)->and($options->logNames())->toBe([]);
        app()->instance(ActivityCacheNamespace::class, $provider);
        $tenant = 'replacement';
        $provider->value = 'scoped-replacement:5';
        expect($query->stats()['total'])->toBe(0)->and($options->logNames())->toBe([]);
        $prepare($replacement, 'replacement');
        DB::purge($name);
        rename($replacement, $file);
        config(['database.connections.' . $name . '.database' => $file]);
        expect($query->stats()['total'])->toBe(1)->and($options->logNames())->toBe(['replacement']);
    } finally {
        config(['activitylog.database_connection' => $previous]);
        DB::setDefaultConnection($previousDefault);
        Activity::clearBootedModels();
        DB::purge($name);
        unlink($file);

        if (is_file($replacement)) {
            unlink($replacement);
        }
    }
});

it('does not age-restamp unsuccessful refreshes, respects hard expiry, and computes exceptions once', function (): void {
    Cache::flush();
    $key = 'coherent-zero';
    expect(FlexibleCache::rememberWithLock($key, 1, 4, static fn (): int => 0))->toBe(0);
    $this->travel(2)->seconds();
    expect(FlexibleCache::rememberWithLock($key, 1, 4, static fn (): null => null))->toBe(0);
    $this->travel(3)->seconds();
    expect(FlexibleCache::rememberWithLock($key, 1, 4, static fn (): null => null))->toBeNull();
    $calls = 0;
    expect(function () use (&$calls): void {
        FlexibleCache::rememberWithLock('throw-once', 1, 4, function () use (&$calls): never {
            $calls++;

            throw new RuntimeException('synthetic');
        });
    })->toThrow(RuntimeException::class);
    expect($calls)->toBe(1);
    expect(FlexibleCache::rememberWithLock('empty', 5, 10, static fn (): array => []))->toBe([])
        ->and(FlexibleCache::rememberWithLock('empty', 5, 10, static fn (): array => ['changed']))->toBe([]);
});

it('does not publish a result when its trusted scope changes during computation', function (): void {
    Cache::flush();
    $revision = 'a';
    $current = function () use (&$revision): bool {
        return $revision === 'a';
    };
    $value = FlexibleCache::rememberWithLock('scope-changing', 10, 20, function () use (&$revision): string {
        $revision = 'b';

        return 'stale';
    }, $current);
    expect($value)->toBeNull()->and(FlexibleCache::rememberWithLock('scope-changing', 10, 20, static fn (): string => 'fresh'))->toBe('fresh');
});
