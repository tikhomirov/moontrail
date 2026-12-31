<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\MoonTrail\Activity\DatabaseActivityQuery;
use MoonShine\MoonTrail\Activity\NullActivityQuery;
use MoonShine\MoonTrail\Activity\SpatieActivityQuery;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityDetailModal;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityDiffModal;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityIndex;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityTimeline;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityTimelineModal;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Contracts\ActivityScopeProvider;
use MoonShine\MoonTrail\Contracts\ScopedActivityQueryContract;
use MoonShine\MoonTrail\Pages\MoonTrailIndexPage;
use MoonShine\MoonTrail\Resources\MoonTrailResource;
use MoonShine\MoonTrail\Support\ActivityAuthorizationResolver;
use MoonShine\MoonTrail\Support\ActivityFilterOptionsProvider;
use MoonShine\MoonTrail\Support\ActivityLogFilterData;
use MoonShine\MoonTrail\Support\ActivityScopeResolver;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;
use MoonShine\MoonTrail\Tests\Fixtures\AllowRollbackPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\DenyRollbackPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\RecordViewPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\TestAdmin;
use MoonShine\MoonTrail\Tests\Fixtures\TestAutoTrackedPost;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use MoonShine\MoonTrail\Versioning\VersionManager;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

beforeEach(function (): void {
    $this->actingAsRecordViewer();
    Livewire::component('moontrail-diff-modal', ActivityDiffModal::class);
    Livewire::component('moontrail-detail-modal', ActivityDetailModal::class);
    Livewire::component('moontrail-timeline-modal', ActivityTimelineModal::class);
});

it('does not enumerate global activity without a trusted discovery scope', function (): void {
    $post = TestPost::query()->create(['name' => 'No disclosure']);
    Activity::query()->create([
        'subject_type' => $post->getMorphClass(), 'subject_id' => $post->id,
        'log_name'     => 'Forbidden global log', 'event' => 'updated', 'description' => 'Forbidden global marker',
        'properties'   => ['attributes' => ['name' => 'Secret']],
    ]);

    $resource = app(MoonTrailResource::class);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $items = $resource->getItems();
    expect($items->total())->toBe(0);
    expect(collect(DB::getQueryLog())->contains(fn (array $entry): bool => str_contains($entry['query'], 'activity_log')))->toBeFalse();
    DB::disableQueryLog();

    config()->set('moontrail.ui_adapter', 'livewire');
    $this->actingAs(TestAdmin::query()->firstOrFail(), 'web');
    Livewire::test(ActivityIndex::class)
        ->assertStatus(200)
        ->assertDontSee('Forbidden global marker')
        ->assertDontSee('Forbidden global log');
});

final class ScopedFixtureProvider implements ActivityScopeProvider
{
    /** @param iterable<mixed> $candidates */
    public function __construct(public iterable $candidates) {}

    public function subjects(Model $actor): iterable
    {
        yield from $this->candidates;
    }
}

final class ScopedOwnerPolicy
{
    public function view(TestAdmin $actor, TestPost $model): bool
    {
        return $actor->email === $model->email;
    }
}

/** Package-owned scoped queries must use only the selected activity storage. */
function scopedFixtureRow(string $table, string $type, int $id, ?string $log, string $description, string $event = 'updated'): int
{
    $row = [
        'subject_type' => $type, 'subject_id' => $id,
        'log_name'     => $log, 'description' => $description, 'event' => $event,
        'properties'   => json_encode(['attributes' => ['secret' => 'RAW_JSON_SENTINEL']]),
        'causer_type'  => 'Forbidden\\UntrustedType', 'causer_id' => 999,
        'created_at'   => now(),
    ];

    if ($table === 'moontrail_activity_log') {
        $row += ['model_type' => $type, 'model_id' => $id];
    }

    return DB::table($table)->insertGetId($row);
}

it('scopes real MoonShine and Livewire page count options search and actor changes before pagination', function (bool $native): void {
    $actor = TestAdmin::query()->firstOrFail();
    $other = TestAdmin::query()->create(['name' => 'Other', 'email' => 'other-owner@example.test']);
    DB::table('test_posts')->insert([
        ['id' => 100, 'name' => 'First subject', 'email' => $actor->email],
        ['id' => 101, 'name' => 'Second subject', 'email' => $other->email],
    ]);
    Gate::policy(TestPost::class, ScopedOwnerPolicy::class);
    Gate::policy(TestAutoTrackedPost::class, RecordViewPolicy::class);
    app()->instance(ActivityScopeProvider::class, new ScopedFixtureProvider([
        ['type' => TestPost::class, 'id' => 100],
        ['type' => TestAutoTrackedPost::class, 'id' => 101],
        // A provider candidate alone is not a permission grant.
        ['type' => TestPost::class, 'id' => 101],
    ]));
    $table = $native ? 'moontrail_activity_log' : 'activity_log';
    app()->instance(ActivityQueryContract::class, $native ? new DatabaseActivityQuery : new SpatieActivityQuery);
    config()->set('moontrail.ui.per_page', 1);
    config()->set('moontrail.filter_options.static.log_names', ['allowed-log', 'owner-private']);
    config()->set('moontrail.isolated_log_names', ['private-log']);
    config()->set('moontrail.ui.search_in_json', true);
    // Warm the trusted raw cache under a privileged context; never reuse it in UI.
    config()->set('moontrail.ui.stats_cache.enabled', true);
    config()->set('moontrail.filter_options.cache.enabled', true);
    $first = scopedFixtureRow($table, TestPost::class, 100, 'allowed-log', 'ALLOWED_FIRST');
    $hidden = scopedFixtureRow($table, TestPost::class, 101, 'owner-private', 'DENIED_OWNER');
    $second = scopedFixtureRow($table, TestAutoTrackedPost::class, 101, null, 'ALLOWED_SECOND', 'created');
    $cross = scopedFixtureRow($table, TestAutoTrackedPost::class, 100, 'cross-private', 'DENIED_CROSS', 'deleted');
    $isolated = scopedFixtureRow($table, TestPost::class, 100, 'private-log', 'ISOLATED_SECRET');
    app(ActivityQueryContract::class)->stats();
    expect(app(ActivityFilterOptionsProvider::class)->logNames())->toContain('owner-private', 'cross-private');

    $read = app(ActivityScopeResolver::class)->read();
    expect($read->isAvailable())->toBeTrue()
        ->and($read->stats())->toBe(['total' => 2, 'created' => 1, 'updated' => 1, 'deleted' => 0, 'other' => 0])
        ->and($read->options('log_name'))->toBe(['allowed-log' => 'allowed-log'])
        ->and($read->options('causer_type'))->toBe([])
        ->and($read->options('event'))->not->toHaveKey('deleted');
    $resource = app(MoonTrailResource::class);
    $items = $resource->getItems();
    expect($items->total())->toBe(2)->and($items->lastPage())->toBe(2)
        ->and($items->items()[0]->id)->toBe($second);
    // All MoonShine query hooks must inherit the same exact scope/projection.
    expect($resource->getQuery()->pluck('id')->all())->toBe([$second, $first])
        ->and($resource->newQuery()->first()->getAttributes())->not->toHaveKey('properties')
        ->and($resource->newQuery()->first()->getAttributes())->not->toHaveKey('causer_id');
    expect($resource->getQuery()->where('id', $first)->orWhere('id', $hidden)->pluck('id')->all())->toBe([$first])
        ->and($resource->getQuery()->select('*')->first()->getAttributes())->not->toHaveKey('properties');
    request()->query->set('_parentId', 'subject-100');
    expect(fn () => $resource->getQuery())->toThrow(NotFoundHttpException::class);
    request()->query->remove('_parentId');
    $page = $resource->getIndexPage();
    $kpi = (new ReflectionMethod(MoonTrailIndexPage::class, 'renderKpiBlock'))->invoke($page);
    $filters = (new ReflectionMethod(MoonTrailIndexPage::class, 'renderInlineFilters'))->invoke($page);
    expect($kpi)->toContain('ms-al-kpi-value')->and($filters)->toContain('allowed-log')
        ->and($filters)->not->toContain('owner-private', 'cross-private', 'private-log');
    // Real MoonShine table fields render only the already-scoped projected models.
    $html = $resource->getIndexFields()->map(static function (object $field) use ($items, $resource): string {
        $field->fillCast($items->items()[0], $resource->getCaster());
        $rendered = $field->preview();

        return is_string($rendered) ? $rendered : $rendered->render();
    })->implode('');
    expect($html)->toContain('TestAutoTrackedPost')->not->toContain('ALLOWED_SECOND', 'DENIED_CROSS');

    // Discovery is not a restrictive ACL; direct independently authorized lookup still works.
    $resource->setItemID($cross);
    expect($resource->findItem())->not->toBeNull();
    $resource->setItemID($hidden);
    expect($resource->findItem())->toBeNull();
    $resource->setItemID($isolated);
    expect($resource->findItem())->toBeNull();
    $this->withoutMiddleware()->get(route('moonshine.moontrail.diff', ['activity' => $isolated]))->assertNotFound();

    // Positive subject-scoped listing needs no global discovery provider.
    app()->forgetInstance(ActivityScopeProvider::class);
    $subject = TestPost::query()->findOrFail(100);
    expect(app(ActivityScopeResolver::class)->read($subject)->stats()['total'])->toBe(1);
    app()->instance(ActivityScopeProvider::class, new ScopedFixtureProvider([
        ['type' => TestPost::class, 'id' => 100],
        ['type' => TestAutoTrackedPost::class, 'id' => 101],
        ['type' => TestPost::class, 'id' => 101],
    ]));

    config()->set('moontrail.ui_adapter', 'livewire');
    $this->actingAs($actor, 'web');
    DB::enableQueryLog();
    DB::flushQueryLog();
    $live = Livewire::test(ActivityIndex::class)->assertSee('act-row-' . $second)
        ->assertDontSee('act-row-' . $hidden)->assertDontSee('act-row-' . $cross)->assertDontSee('act-row-' . $isolated);
    $live->call('setPage', 2)->assertSee('act-row-' . $first)->assertDontSee('act-row-' . $hidden);
    $live->set('search', 'RAW_JSON_SENTINEL')->assertDontSee('act-row-' . $first)->assertDontSee('act-row-' . $second);
    $live->set('search', 'DENIED_OWNER')->assertSee(__('moontrail::ui.no_records_found'));
    // Relation queries could attempt to instantiate a nonexistent causer class; none may be emitted.
    expect(collect(DB::getQueryLog())->contains(fn (array $entry): bool => str_contains($entry['query'], 'Forbidden')))->toBeFalse();
    DB::disableQueryLog();

    // Current actor and policy re-evaluated, warmed raw cache irrelevant.
    $this->actingAs($other, 'web');
    $live->set('search', '')->assertSee('act-row-' . $second)->assertDontSee('act-row-' . $first);
    expect(app(ActivityScopeResolver::class)->read()->options('log_name'))->toBe(['owner-private' => 'owner-private']);
    Gate::policy(TestPost::class, DenyRollbackPolicy::class);
    expect(app(ActivityScopeResolver::class)->read()->stats()['total'])->toBe(1);
})->with([false, true]);

it('requires server lock and explicit isolated ability and denies raw lock flags', function (): void {
    DB::table('test_posts')->insert(['id' => 100, 'name' => 'Visible subject']);
    app()->instance(ActivityScopeProvider::class, new ScopedFixtureProvider([['type' => TestPost::class, 'id' => 100]]));
    config()->set('moontrail.isolated_log_names', ['private']);
    $public = scopedFixtureRow('activity_log', TestPost::class, 100, 'public', 'PUBLIC_MARKER');
    $secret = scopedFixtureRow('activity_log', TestPost::class, 100, 'private', 'SECRET_MARKER');
    config()->set('moontrail.ui_adapter', 'livewire');
    $this->actingAs(TestAdmin::query()->firstOrFail(), 'web');

    $read = app(ActivityScopeResolver::class)->read();
    expect($read->paginate(ActivityLogFilterData::fromArray(['log_name' => 'private', 'locked_log' => true]))->total())->toBe(0);
    Livewire::test(ActivityIndex::class, ['onlyLogName' => 'private'])->assertDontSee('act-row-' . $secret);
    Gate::define('viewMoonTrailIsolatedLog', static fn (TestAdmin $actor, TestPost $subject, string $log): bool => $subject->id === 100 && $log === 'private');
    Livewire::test(ActivityIndex::class, ['onlyLogName' => 'private'])
        ->assertSee('act-row-' . $secret)->assertDontSee('act-row-' . $public)->set('logName', 'public')->assertSee('act-row-' . $secret);
    Livewire::test(ActivityIndex::class)->assertSee('act-row-' . $public)->assertDontSee('act-row-' . $secret);
    $this->actingAs(TestAdmin::query()->firstOrFail(), MoonShineAuth::getGuardName());
    config()->set('moontrail.ui_adapter', 'moonshine');
    $this->withoutMiddleware()->get(route('moonshine.moontrail.diff', ['activity' => $secret]))->assertOk();
});

it('bounds malformed nonfinite and duplicate scope before any activity metadata or SQL', function (): void {
    DB::table('test_posts')->insert(['id' => 100, 'name' => 'Allowed']);
    scopedFixtureRow('activity_log', TestPost::class, 100, 'public', 'VISIBLE');
    $tuple = ['type' => TestPost::class, 'id' => 100];

    foreach ([[['type' => TestPost::class, 'id' => []]], array_fill(0, 201, $tuple), (static function () use ($tuple): iterable {
        while (true) {
            yield $tuple;
        }
    })()] as $candidates) {
        app()->instance(ActivityScopeProvider::class, new ScopedFixtureProvider($candidates));
        DB::enableQueryLog();
        DB::flushQueryLog();
        $read = app(ActivityScopeResolver::class)->read();
        expect($read->isAvailable())->toBeFalse()->and($read->stats())->toBe([]);
        expect(collect(DB::getQueryLog())->contains(fn (array $entry): bool => str_contains($entry['query'], 'activity_log')))->toBeFalse();
        DB::disableQueryLog();
    }

    app()->instance(ActivityScopeProvider::class, new ScopedFixtureProvider(array_fill(0, 200, $tuple)));
    $read = app(ActivityScopeResolver::class)->read();
    expect($read->isAvailable())->toBeTrue()->and($read->stats()['total'])->toBe(1);
    app()->instance(ActivityScopeProvider::class, new ScopedFixtureProvider([]));
    expect(app(ActivityScopeResolver::class)->read()->isAvailable())->toBeTrue();
    app()->instance(ActivityQueryContract::class, new NullActivityQuery);
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(app(ActivityScopeResolver::class)->read()->isAvailable())->toBeFalse()->and(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
});

it('does not call legacy custom raw query methods for unauthorized discovery', function (): void {
    $query = Mockery::mock(ActivityQueryContract::class);
    $query->shouldNotReceive('modelClass', 'paginate', 'stats', 'distinctValues', 'find');
    app()->instance(ActivityQueryContract::class, $query);
    app()->instance(ActivityScopeProvider::class, new ScopedFixtureProvider([]));
    expect(app(ActivityScopeResolver::class)->read()->isAvailable())->toBeFalse();
    $resource = app(MoonTrailResource::class);
    expect($resource->getItems()->total())->toBe(0);
    expect(fn () => $resource->getQuery())->toThrow(NotFoundHttpException::class);
});

it('uses exact paired type and log comparisons on NOCASE storage', function (): void {
    DB::table('test_posts')->insert(['id' => 100, 'name' => 'Allowed']);
    Schema::drop('activity_log');
    DB::statement('CREATE TABLE activity_log (
        id INTEGER PRIMARY KEY, subject_type TEXT COLLATE NOCASE, subject_id INTEGER,
        log_name TEXT COLLATE NOCASE, event TEXT COLLATE NOCASE, description TEXT,
        properties TEXT, causer_type TEXT, causer_id INTEGER, created_at TEXT, updated_at TEXT
    )');
    $oldMap = Relation::morphMap();
    $oldRequired = Relation::requiresMorphMap();
    Relation::enforceMorphMap(['audit' => TestPost::class, 'AUDIT' => TestAutoTrackedPost::class], merge: false);
    config()->set('moontrail.isolated_log_names', ['secret']);
    config()->set('moontrail.filter_options.static.log_names', ['SECRET']);

    try {
        app()->instance(ActivityScopeProvider::class, new ScopedFixtureProvider([['type' => 'audit', 'id' => 100]]));
        $visible = scopedFixtureRow('activity_log', 'audit', 100, 'SECRET', 'EXACT_CASE_NEIGHBOR');
        $null = scopedFixtureRow('activity_log', 'audit', 100, null, 'NULL_LOG_VISIBLE');
        $isolated = scopedFixtureRow('activity_log', 'audit', 100, 'secret', 'ISOLATED_CASE');
        scopedFixtureRow('activity_log', 'AUDIT', 100, 'SECRET', 'WRONG_ALIAS');
        expect(DB::table('activity_log')->where('subject_type', 'audit')->count())->toBe(4);

        $read = app(ActivityScopeResolver::class)->read();
        expect($read->builder()?->pluck('id')->all())->toBe([$visible, $null])
            ->and($read->options('log_name'))->toBe(['SECRET' => 'SECRET'])
            ->and($read->paginate(ActivityLogFilterData::fromArray(['subject_type' => 'AUDIT']))->total())->toBe(0)
            ->and($read->paginate(ActivityLogFilterData::fromArray(['log_name' => 'secret', 'locked_log' => true]))->total())->toBe(0)
            ->and($read->paginate(ActivityLogFilterData::fromArray(['log_name' => 'SECRET']))->total())->toBe(1);

        $resource = app(MoonTrailResource::class);
        $resource->setItemID($isolated);
        expect($resource->findItem())->toBeNull();
        $resource->setItemID($visible);
        expect($resource->findItem())->not->toBeNull();
    } finally {
        Relation::morphMap($oldMap, merge: false);
        Relation::requireMorphMap($oldRequired);
    }
});

it('supports the full unique identity cap and rejects provider exceptions safely', function (): void {
    $rows = [];
    $tuples = [];

    foreach (range(100, 299) as $id) {
        $rows[] = ['id' => $id, 'name' => 'Fixture'];
        $tuples[] = ['type' => TestPost::class, 'id' => $id];
    }
    DB::table('test_posts')->insert($rows);
    scopedFixtureRow('activity_log', TestPost::class, 299, 'visible', 'CAP_LAST');
    app()->instance(ActivityScopeProvider::class, new ScopedFixtureProvider($tuples));
    $read = app(ActivityScopeResolver::class)->read();
    expect($read->isAvailable())->toBeTrue()
        ->and(count($read->builder()?->getBindings() ?? []))->toBeLessThan(999)
        ->and($read->stats()['total'])->toBe(1);
    app()->instance(ActivityScopeProvider::class, new class implements ActivityScopeProvider
    {
        public function subjects(Model $actor): iterable
        {
            throw new RuntimeException('provider exception fixture');
        }
    });
    DB::enableQueryLog();
    DB::flushQueryLog();
    $read = app(ActivityScopeResolver::class)->read();
    expect($read->isAvailable())->toBeFalse()->and(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
});

it('falls back after count failure only through a clone of the scoped query', function (): void {
    DB::table('test_posts')->insert([['id' => 100, 'name' => 'Allowed'], ['id' => 101, 'name' => 'Other']]);
    app()->instance(ActivityScopeProvider::class, new ScopedFixtureProvider([['type' => TestPost::class, 'id' => 100]]));
    $visible = scopedFixtureRow('activity_log', TestPost::class, 100, 'public', 'VISIBLE_FALLBACK');
    scopedFixtureRow('activity_log', TestPost::class, 101, 'foreign', 'DENIED_FALLBACK');
    $read = app(ActivityScopeResolver::class)->read();
    $failedCount = false;
    DB::listen(static function (QueryExecuted $event) use (&$failedCount): void {
        if (! $failedCount && str_contains($event->sql, 'count(*)') && str_contains($event->sql, 'activity_log')) {
            $failedCount = true;

            throw new RuntimeException('synthetic count timeout');
        }
    });
    $page = $read->paginate(new ActivityLogFilterData);
    expect($failedCount)->toBeTrue()->and($page->items())->toHaveCount(1)
        ->and($page->items()[0]->id)->toBe($visible);
});

it('does not disclose linked isolated snapshots through general history or direct rollback', function (): void {
    DB::table('test_posts')->insert(['id' => 100, 'name' => 'Current']);
    $post = TestPost::query()->findOrFail(100);
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    config()->set('moontrail.isolated_log_names', ['private']);
    $public = scopedFixtureRow('activity_log', TestPost::class, 100, 'public', 'Public log');
    $secret = scopedFixtureRow('activity_log', TestPost::class, 100, 'private', 'Private log');
    $manager = app(VersionManager::class);
    $normal = $manager->createVersion($post, 'created', $public);
    $normal->update(['snapshot' => ['name' => 'Public snapshot']]);
    DB::table('moontrail_version_ledger')->where('subject_type', TestPost::class)->where('subject_key', '100')->update(['high_water' => 98]);
    $isolated = $manager->createVersion($post, 'updated', $secret);
    $isolated->update(['snapshot' => ['name' => 'PRIVATE_VERSION_MARKER']]);

    $records = app(RecordAuthorizationResolver::class);
    expect(fn () => $records->versions($post))->toThrow(AuthorizationException::class);
    expect(fn () => $records->version($normal->id))->toThrow(AuthorizationException::class);
    expect(fn () => $records->version($isolated->id))->toThrow(AuthorizationException::class);
    $this->withoutMiddleware()->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $isolated->id])->assertNotFound();
    expect($post->fresh()?->name)->toBe('Current');

    config()->set('moontrail.ui_adapter', 'livewire');
    $this->actingAs(TestAdmin::query()->firstOrFail(), 'web');
    Livewire::test(ActivityTimeline::class, ['model' => $post])
        ->assertSee(__('moontrail::ui.version_history_unavailable'))->assertDontSee('#1')->assertDontSee('#99')->assertDontSee('PRIVATE_VERSION_MARKER')
        ->call('selectVersion', $normal->id)->assertForbidden();

    config()->set('moontrail.isolated_log_names', []);
    expect($records->versions($post)->max('version'))->toBe(99)
        ->and($records->version($normal->id)->id)->toBe($normal->id);
    Livewire::test(ActivityTimeline::class, ['model' => $post])
        ->assertSee('#1')->assertSee('#99')
        ->call('selectVersion', $normal->id)->assertSet('confirmation', null);
});

it('preserves trusted legacy raw API without exposing its results in secure UI', function (): void {
    $query = Mockery::mock(ActivityQueryContract::class);
    $query->shouldReceive('paginate')->once()->with([])->andReturn(new LengthAwarePaginator([], 17, 20, 1));
    $query->shouldNotReceive('modelClass', 'stats', 'distinctValues', 'find');
    app()->instance(ActivityQueryContract::class, $query);
    app()->instance(ActivityScopeProvider::class, new ScopedFixtureProvider([]));
    expect($query->paginate([])->total())->toBe(17);
    expect(app(MoonTrailResource::class)->getItems()->total())->toBe(0);
    $this->withoutMiddleware()->get(route('moonshine.moontrail.diff', ['activity' => 1]))->assertNotFound();
});

it('rejects guest direct record lookup before scoped adapter metadata', function (): void {
    MoonShineAuth::getGuard()->logout();
    $query = Mockery::mock(ScopedActivityQueryContract::class);
    $query->shouldNotReceive('modelClass', 'find', 'paginate', 'stats', 'distinctValues');
    expect(app(ActivityAuthorizationResolver::class)->find($query, 123))->toBeNull();
});

it('requires archive permission during discovery and denies a foreign activity store before its metadata', function (): void {
    DB::table('test_posts')->insert(['id' => 100, 'name' => 'Archived', 'deleted_at' => now()]);
    scopedFixtureRow('activity_log', TestPost::class, 100, 'public', 'ARCHIVED_MARKER');
    app()->instance(ActivityScopeProvider::class, new ScopedFixtureProvider([['type' => TestPost::class, 'id' => 100]]));
    expect(app(ActivityScopeResolver::class)->read()->stats()['total'])->toBe(0);
    Gate::define('viewMoonTrailArchive', static fn (TestAdmin $actor, TestPost $model): bool => $model->id === 100);
    expect(app(ActivityScopeResolver::class)->read()->stats()['total'])->toBe(1);

    config()->set('database.connections.other', config('database.connections.testing'));
    Schema::connection('other')->create('activity_log', static function (Blueprint $table): void {
        $table->id();
        $table->string('subject_type');
        $table->integer('subject_id');
        $table->string('log_name');
        $table->string('event');
        $table->string('description');
        $table->timestamp('created_at')->nullable();
    });
    DB::connection('other')->table('activity_log')->insert([
        'id'       => 1, 'subject_type' => TestPost::class, 'subject_id' => 100,
        'log_name' => 'foreign', 'event' => 'updated', 'description' => 'FOREIGN_STORE_MARKER',
    ]);
    config()->set('activitylog.database_connection', 'other');
    $foreign = DB::connection('other');
    $foreign->enableQueryLog();
    $foreign->flushQueryLog();

    try {
        $read = app(ActivityScopeResolver::class)->read();
        expect($read->isAvailable())->toBeFalse()->and($read->stats())->toBe([])
            ->and($foreign->getQueryLog())->toBe([]);
    } finally {
        $foreign->disableQueryLog();
        config()->set('activitylog.database_connection', 'testing');
    }
});
