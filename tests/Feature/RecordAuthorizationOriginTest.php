<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use MoonShine\Contracts\Core\DependencyInjection\ConfiguratorContract;
use MoonShine\MoonTrail\Activity\NullActivityQuery;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityTimeline as LivewireTimeline;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityTimelineModal;
use MoonShine\MoonTrail\Components\ActivityTimeline;
use MoonShine\MoonTrail\Contracts\ScopedActivityQueryContract;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\MoonTrailObserver;
use MoonShine\MoonTrail\Support\ActivityAuthorizationResolver;
use MoonShine\MoonTrail\Support\ActivityDetailPresenter;
use MoonShine\MoonTrail\Support\MoonTrailAuthResolver;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;
use MoonShine\MoonTrail\Tests\Fixtures\AllowRollbackPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\TestAdmin;
use MoonShine\MoonTrail\Tests\Fixtures\TestCustomActivity;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use MoonShine\MoonTrail\Tests\Fixtures\TestPostResource;
use MoonShine\MoonTrail\Versioning\VersionManager;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->actingAsRecordViewer();
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
});

function originFixtures(): array
{
    $local = TestPost::query()->create(['name' => 'Local origin']);
    $local->update(['name' => 'Local current']);
    $version = $local->versions()->where('version', 1)->firstOrFail();

    config()->set('database.connections.other', config('database.connections.testing'));
    Schema::connection('other')->create('test_posts', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->softDeletes();
        $table->timestamps();
    });
    Schema::connection('other')->create('model_versions', static function (Blueprint $table): void {
        $table->id();
        $table->string('versionable_type');
        $table->unsignedBigInteger('versionable_id');
        $table->unsignedInteger('version');
        $table->json('snapshot');
        $table->string('event');
        $table->timestamps();
    });
    DB::connection('other')->table('test_posts')->insert(['id' => $local->id, 'name' => 'Foreign secret']);
    DB::connection('other')->table('model_versions')->insert([
        'id'               => $version->id,
        'versionable_type' => $local->getMorphClass(),
        'versionable_id'   => $local->id,
        'version'          => 1,
        'snapshot'         => json_encode(['name' => 'Foreign snapshot secret']),
        'event'            => 'created',
    ]);

    return [$local, $version, TestPost::on('other')->findOrFail($local->id), ModelVersion::on('other')->findOrFail($version->id)];
}

it('rejects a mounted foreign model and a preset foreign snapshot despite colliding IDs', function (): void {
    [$local, $version, $foreign, $foreignVersion] = originFixtures();
    $viewer = TestAdmin::query()->firstOrFail();
    config()->set('moontrail.ui_adapter', 'livewire');
    $this->actingAs($viewer, 'web');

    Livewire::test(LivewireTimeline::class, ['model' => $local])->assertStatus(200)
        ->call('selectVersion', $version->id)->assertSet('selectedVersionId', $version->id);
    Livewire::test(LivewireTimeline::class, ['model' => $foreign])->assertForbidden();

    $resource = app(TestPostResource::class);
    $resource->setItem($local);
    expect((string) ActivityTimeline::make('Local history', $resource)->setVersions([$version])->render())->toContain('Local history');
    expect(fn (): Renderable|Closure|string => ActivityTimeline::make('Foreign history', $resource)->setVersions([$foreignVersion])->render())
        ->toThrow(AuthorizationException::class);
    expect(fn (): Renderable|Closure|string => ActivityTimeline::make('Foreign history')->setVersions([$foreignVersion])->render())
        ->toThrow(AuthorizationException::class);
});

it('binds resource and standalone preset versions to a single subject', function (): void {
    [$local, $version] = originFixtures();
    $other = TestPost::query()->create(['name' => 'Different authorized subject']);
    $otherVersion = $other->versions()->firstOrFail();
    $resource = app(TestPostResource::class);
    $resource->setItem($local);

    expect(fn (): Renderable|Closure|string => ActivityTimeline::make('Incorrect resource', $resource)->setVersions([$otherVersion])->render())
        ->toThrow(AuthorizationException::class);
    expect(fn (): Renderable|Closure|string => ActivityTimeline::make('Mixed subjects')->setVersions([$version, $otherVersion])->render())
        ->toThrow(AuthorizationException::class);
});

it('rejects rebound default connection for actual controller and presenter reads', function (): void {
    [$local, $version, $foreign, $foreignVersion] = originFixtures();
    $activity = Activity::query()->where('subject_id', $local->id)->firstOrFail();
    $presenter = app(ActivityDetailPresenter::class);
    expect($presenter->historyData($activity))->toHaveKey('timeline');

    config()->set('database.default', 'other');

    try {
        expect(fn () => $presenter->historyData($activity))->toThrow(AuthorizationException::class);
        $this->withoutMiddleware()->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $version->id])->assertNotFound();
        $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => 99999])->assertNotFound();
    } finally {
        config()->set('database.default', 'testing');
    }

    expect($local->fresh()?->name)->toBe('Local current')
        ->and($foreign->fresh()?->name)->toBe('Foreign secret')
        ->and($foreignVersion->fresh()?->snapshot)->toBe(['name' => 'Foreign snapshot secret']);

    $confirmation = $this->withSession([])->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $version->id])->assertOk()->json('confirmation');
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $version->id, 'confirmation' => $confirmation])->assertRedirect();
    expect($local->fresh()?->name)->toBe('Local origin')
        ->and($foreign->fresh()?->name)->toBe('Foreign secret');
});

it('denies a Livewire timeline when its origin changes after mount', function (): void {
    [$local, $version] = originFixtures();
    config()->set('moontrail.ui_adapter', 'livewire');
    $this->actingAs(TestAdmin::query()->firstOrFail(), 'web');
    $timeline = Livewire::test(LivewireTimeline::class, ['model' => $local])->assertStatus(200);

    config()->set('database.default', 'other');
    config()->set('moontrail.authorization.isolated_connection', 'other');

    try {
        $timeline->call('selectVersion', $version->id)->assertForbidden();
    } finally {
        config()->set('database.default', 'testing');
        config()->set('moontrail.authorization.isolated_connection', 'testing');
    }
});

it('binds timeline listing max and selection to exact morph aliases on case insensitive storage', function (): void {
    // Synthetic variant of the version table. Real MySQL installations often use CI collations.
    Schema::drop('model_versions');
    DB::statement('CREATE TABLE model_versions (
        id INTEGER PRIMARY KEY, identity_digest TEXT, identity_generation TEXT, versionable_type TEXT COLLATE NOCASE NOT NULL,
        versionable_id INTEGER NOT NULL, version INTEGER NOT NULL, snapshot TEXT,
        activity_id INTEGER, author_type TEXT, author_id INTEGER, event TEXT,
        is_rollback INTEGER DEFAULT 0, rollback_to_version INTEGER,
        created_at TEXT, updated_at TEXT
    )');
    (require __DIR__ . '/../../database/migrations/2026_12_31_000007_add_activity_provenance.php')->up();
    Schema::create('other_posts', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->softDeletes();
        $table->timestamps();
    });

    DB::table('test_posts')->insert(['id' => 100, 'name' => 'Allowed current']);
    DB::table('other_posts')->insert(['id' => 100, 'name' => 'Other subject']);
    $oldMap = Relation::morphMap();
    $oldRequired = Relation::requiresMorphMap();
    Relation::enforceMorphMap(['audit' => TestPost::class, 'AUDIT' => CollationOtherPost::class, 'admin' => TestAdmin::class], merge: false);
    Gate::policy(CollationOtherPost::class, AllowRollbackPolicy::class);

    try {
        $local = TestPost::query()->findOrFail(100);
        $manager = app(VersionManager::class);
        $localVersion = $manager->createVersion($local, 'created');
        $localVersion->update(['snapshot' => ['name' => 'Allowed snapshot']]);
        $foreign = CollationOtherPost::query()->findOrFail(100);
        $foreignVersion = $manager->createVersion($foreign, 'updated');
        DB::table('moontrail_version_ledger')->where('subject_type', 'AUDIT')->update(['high_water' => 99]);
        $foreignVersion->update(['version' => 99, 'snapshot' => ['name' => 'Forbidden snapshot']]);

        // Prove the fixture genuinely matches both rows under the column's default collation.
        expect(ModelVersion::query()->where('versionable_type', 'audit')->count())->toBe(2);

        config()->set('moontrail.ui_adapter', 'livewire');
        $this->actingAs(TestAdmin::query()->firstOrFail(), 'web');

        $timeline = Livewire::test(LivewireTimeline::class, ['model' => $local])
            ->assertStatus(200)->assertSee('#1')->assertDontSee('#99');
        $timeline->call('selectVersion', $localVersion->id)
            ->assertSet('confirmation', null)->assertSee('Allowed snapshot')
            ->assertDontSee('Forbidden snapshot');
        $timeline->call('selectVersion', $foreignVersion->id)->assertForbidden();

        expect(fn () => app(RecordAuthorizationResolver::class)->version($foreignVersion->id, $local))
            ->toThrow(AuthorizationException::class);
        expect(app(RecordAuthorizationResolver::class)->version($localVersion->id, $local)->id)->toBe($localVersion->id);
        expect(app(RecordAuthorizationResolver::class)->version($foreignVersion->id)->id)->toBe($foreignVersion->id);
    } finally {
        Relation::morphMap($oldMap, merge: false);
        Relation::requireMorphMap($oldRequired);
    }
});

it('rejects malformed guards without default guard fallback', function (): void {
    config()->set('moontrail.ui_adapter', 'livewire');
    $this->actingAs(TestAdmin::query()->firstOrFail(), 'web');
    $resolver = app(MoonTrailAuthResolver::class);

    foreach ([null, false, 0, 40, '', '0', '  ', 'unknown-guard'] as $guard) {
        config()->set('moontrail.auth_guard', $guard);
        expect($resolver->resolveUser())->toBeNull();
    }

    config()->set('moontrail.auth_guard', 'web');
    expect($resolver->resolveUser())->toBeInstanceOf(TestAdmin::class);
});

it('rejects a falsey MoonShine guard without authenticating the default guard', function (): void {
    $actor = TestAdmin::query()->create(['name' => 'Default web actor', 'email' => 'default-web@example.test']);
    $this->actingAs($actor, 'web');
    $resolver = app(MoonTrailAuthResolver::class);
    $config = moonshineConfig();
    app()->instance(ConfiguratorContract::class, $config);
    $viewer = TestAdmin::query()->firstOrFail();
    config()->set('auth.guards.audit-guard', config('auth.guards.web'));
    auth()->guard('audit-guard')->setUser($viewer);
    auth()->shouldUse('web');

    try {
        foreach (['', '0', 'unknown-guard'] as $guard) {
            moonshineConfig()->set('auth.guard', $guard);
            expect(moonshineConfig()->getGuard())->toBe($guard)
                ->and($resolver->resolveUser())->toBeNull();
        }

        moonshineConfig()->set('auth.guard', 'audit-guard');
        expect($resolver->resolveUser()?->is($viewer))->toBeTrue();
    } finally {
        app()->forgetInstance(ConfiguratorContract::class);
    }
});

it('does not instantiate or query untrusted morph types and respects enforced aliases', function (): void {
    $post = TestPost::query()->create(['name' => 'Mapped subject']);
    $activity = Activity::query()->where('subject_id', $post->id)->firstOrFail();
    $this->withoutMiddleware();
    $oldMap = Relation::morphMap();
    $oldRequired = Relation::requiresMorphMap();
    Relation::enforceMorphMap(['trusted-post' => TestPost::class, 'abstract' => AbstractAuditSubject::class,
        'missing'                             => MissingTableAuditSubject::class, 'requires-argument' => RequiresArgumentAuditSubject::class], merge: false);

    try {
        $resolver = app(RecordAuthorizationResolver::class);

        foreach (['unknown', TestPost::class, AbstractAuditSubject::class, 'abstract', 'missing', 'requires-argument', TestAdmin::class] as $type) {
            expect(fn () => $resolver->subject($type, $post->id))->toThrow(AuthorizationException::class);
            $activity->update(['subject_type' => $type]);
            $this->get(route('moonshine.moontrail.diff', ['activity' => $activity->id]))->assertNotFound();
        }
        expect($resolver->subject('trusted-post', $post->id)->is($post))->toBeTrue();
        $activity->update(['subject_type' => 'trusted-post']);
        $this->get(route('moonshine.moontrail.diff', ['activity' => $activity->id]))->assertOk();
        config()->set('moontrail.ui_adapter', 'livewire');
        $this->actingAs(TestAdmin::query()->firstOrFail(), 'web');
        Livewire::test(ActivityTimelineModal::class)->call('open', 'unknown', $post->id)->assertForbidden();
    } finally {
        Relation::morphMap($oldMap, merge: false);
        Relation::requireMorphMap($oldRequired);
    }
});

it('does not query disabled or incompatible activity storage for either existing or missing IDs', function (): void {
    Schema::dropIfExists('moontrail_activity_log');
    DB::enableQueryLog();
    DB::flushQueryLog();
    $resolver = app(ActivityAuthorizationResolver::class);
    expect($resolver->find(new NullActivityQuery, 1))->toBeNull()
        ->and(DB::getQueryLog())->toBe([]);

    Schema::create('custom_activity_logs', static fn (Blueprint $table) => $table->id());
    DB::table('custom_activity_logs')->insert(['id' => 1]);

    foreach ([IncompatibleAuditActivity::class, TestCustomActivity::class] as $class) {
        $query = Mockery::mock(ScopedActivityQueryContract::class);
        $query->shouldReceive('modelClass')->twice()->andReturn($class);
        $query->shouldNotReceive('find');
        expect($resolver->find($query, 1))->toBeNull()
            ->and($resolver->find($query, 9999))->toBeNull();
    }
    DB::disableQueryLog();
});

abstract class AbstractAuditSubject extends Model {}

final class MissingTableAuditSubject extends Model
{
    protected $table = 'missing_audit_subject';
}

final class IncompatibleAuditActivity extends Model
{
    protected $table = 'custom_activity_logs';
}

final class RequiresArgumentAuditSubject extends Model
{
    public function __construct(string $required)
    {
        parent::__construct(['name' => $required]);
    }
}

final class CollationOtherPost extends TestPost
{
    protected $table = 'other_posts';
}

it('binds a real confirmation to one physical version store even when both stores authorize colliding record and version IDs', function (): void {
    $local = TestPost::query()->create(['name' => 'Local origin']);
    $local->update(['name' => 'Local current']);
    $target = $local->versions()->where('version', 1)->firstOrFail();
    $this->withoutMiddleware()->withSession([]);
    $token = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $target->id])->assertOk()->json('confirmation');
    config()->set('database.connections.other', config('database.connections.testing'));
    Schema::connection('other')->create('test_posts', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->softDeletes();
        $table->timestamps();
    });
    config()->set('database.default', 'other');
    config()->set('moontrail.authorization.isolated_connection', 'other');

    try {
        (require __DIR__ . '/../../database/migrations/2024_01_01_000001_create_model_versions_table.php')->up();
        (require __DIR__ . '/../../database/migrations/2026_12_31_000005_create_version_ledger.php')->up();
        (require __DIR__ . '/../../database/migrations/2026_12_31_000006_create_rollback_consumptions.php')->up();
        (require __DIR__ . '/../../database/migrations/2026_12_31_000007_add_activity_provenance.php')->up();
        $foreign = MoonTrailObserver::withoutTracking(static fn () => TestPost::query()->create(['name' => 'Foreign origin']));
        $manager = app(VersionManager::class);
        $foreignTarget = $manager->createVersion($foreign, 'created');
        MoonTrailObserver::withoutTracking(static fn () => $foreign->update(['name' => 'Foreign current']));
        $manager->createVersion($foreign, 'updated');
        expect($foreign->id)->toBe($local->id)->and($foreignTarget->id)->toBe($target->id);
        $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $foreignTarget->id])->assertOk();
        $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $foreignTarget->id, 'confirmation' => $token])->assertStatus(409);
        expect($foreign->fresh()->name)->toBe('Foreign current');
    } finally {
        config()->set('database.default', 'testing');
        config()->set('moontrail.authorization.isolated_connection', 'testing');
    }
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token])->assertRedirect();
    expect($local->fresh()->name)->toBe('Local origin');
});
