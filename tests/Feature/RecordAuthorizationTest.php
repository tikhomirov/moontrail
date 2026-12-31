<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\MoonTrail\Activity\DatabaseActivityAdapter;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityDetailModal;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityDiffModal;
use MoonShine\MoonTrail\Contracts\ScopedActivityQueryContract;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Support\ActivityAuthorizationResolver;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;
use MoonShine\MoonTrail\Tests\Fixtures\AllowRollbackPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\TestAdmin;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    config()->set('moontrail.authorization.isolated_connection', 'testing');
});

it('does not disclose records to a user with only viewAny', function (): void {
    Gate::policy(TestPost::class, RecordViewAnyOnlyPolicy::class);
    $post = TestPost::query()->create(['name' => 'Private audit fixture']);
    $activity = Activity::query()->where('subject_id', $post->getKey())->firstOrFail();
    $viewer = TestAdmin::query()->create(['name' => 'Viewer', 'email' => 'view-any@example.test']);
    $this->actingAs($viewer, MoonShineAuth::getGuardName())->withoutMiddleware();

    $missing = $this->get(route('moonshine.moontrail.diff', ['activity' => 999999]))->assertNotFound();
    $this->get(route('moonshine.moontrail.diff', ['activity' => $activity->id]))
        ->assertNotFound()
        ->assertDontSee('Private audit fixture');
    expect($missing->getStatusCode())->toBe(404);
});

it('requires explicit isolation even when the subject policy allows view', function (): void {
    config()->set('moontrail.authorization.isolated_connection');
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    $post = TestPost::query()->create(['name' => 'Origin unknown']);
    $activity = Activity::query()->where('subject_id', $post->getKey())->firstOrFail();
    $viewer = TestAdmin::query()->create(['name' => 'Viewer', 'email' => 'origin@example.test']);

    $this->actingAs($viewer, MoonShineAuth::getGuardName())
        ->withoutMiddleware()
        ->get(route('moonshine.moontrail.diff', ['activity' => $activity->id]))
        ->assertNotFound();
});

it('authorizes mapped records using view and not the alias alone', function (): void {
    $oldMap = Relation::morphMap();
    Relation::morphMap(['audit-post' => TestPost::class], merge: false);

    try {
        $post = TestPost::query()->create(['name' => 'Mapped audit fixture']);
        $activity = Activity::query()->where('subject_type', 'audit-post')->firstOrFail();
        $viewer = TestAdmin::query()->create(['name' => 'Viewer', 'email' => 'alias@example.test']);
        $this->actingAs($viewer, MoonShineAuth::getGuardName())->withoutMiddleware();

        $this->get(route('moonshine.moontrail.diff', ['activity' => $activity->id]))->assertNotFound();
        Gate::policy(TestPost::class, AllowRollbackPolicy::class);
        $this->get(route('moonshine.moontrail.diff', ['activity' => $activity->id]))->assertOk();
    } finally {
        Relation::morphMap($oldMap, merge: false);
    }
});

it('requires a separate archive permission for soft-deleted history', function (): void {
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    $post = TestPost::query()->create(['name' => 'Archived audit fixture']);
    $activity = Activity::query()->where('subject_id', $post->getKey())->firstOrFail();
    $post->delete();
    $viewer = TestAdmin::query()->create(['name' => 'Viewer', 'email' => 'archive@example.test']);
    $this->actingAs($viewer, MoonShineAuth::getGuardName())->withoutMiddleware();

    $this->get(route('moonshine.moontrail.diff', ['activity' => $activity->id]))->assertNotFound();
    Gate::define('viewMoonTrailArchive', static fn (TestAdmin $user, TestPost $model): bool => $user->is($viewer) && $model->is($post));
    $this->get(route('moonshine.moontrail.diff', ['activity' => $activity->id]))->assertOk();
});

it('does not write when a subject may be viewed but not rolled back', function (): void {
    Gate::policy(TestPost::class, RecordViewerOnlyPolicy::class);
    $post = TestPost::query()->create(['name' => 'Initial fixture']);
    $post->update(['name' => 'Current fixture']);
    $version = $post->versions()->where('version', 1)->firstOrFail();
    $viewer = TestAdmin::query()->create(['name' => 'Viewer', 'email' => 'rollback@example.test']);
    $this->actingAs($viewer, MoonShineAuth::getGuardName())->withoutMiddleware();

    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $version->getKey()])->assertNotFound();
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => 999999])->assertNotFound();
    expect($post->fresh()?->name)->toBe('Current fixture')
        ->and($post->versions()->count())->toBe(2);
});

it('denies guest and a different authenticated guard without reading a record', function (): void {
    $post = TestPost::query()->create(['name' => 'Guard restricted']);
    $activity = Activity::query()->where('subject_id', $post->getKey())->firstOrFail();
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);

    $this->withoutMiddleware()->get(route('moonshine.moontrail.diff', ['activity' => $activity->id]))->assertNotFound();
    $viewer = TestAdmin::query()->create(['name' => 'Web only', 'email' => 'web-only@example.test']);
    $this->actingAs($viewer, 'web')->get(route('moonshine.moontrail.diff', ['activity' => $activity->id]))->assertNotFound();
});

it('rechecks permission for each actor instead of trusting an earlier allowed read', function (): void {
    $post = TestPost::query()->create(['name' => 'Owner record', 'email' => 'owner@example.test']);
    $activity = Activity::query()->where('subject_id', $post->getKey())->firstOrFail();
    $owner = TestAdmin::query()->create(['name' => 'Owner', 'email' => 'owner@example.test']);
    $other = TestAdmin::query()->create(['name' => 'Other', 'email' => 'other@example.test']);
    Gate::policy(TestPost::class, RecordOwnerPolicy::class);

    $this->actingAs($owner, MoonShineAuth::getGuardName())->withoutMiddleware()
        ->get(route('moonshine.moontrail.diff', ['activity' => $activity->id]))->assertOk();
    $this->actingAs($other, MoonShineAuth::getGuardName())
        ->get(route('moonshine.moontrail.diff', ['activity' => $activity->id]))->assertNotFound()->assertDontSee('Owner record');
});

it('hides unknown types and hard-deleted subjects even with archive ability', function (): void {
    $post = TestPost::query()->create(['name' => 'Gone record']);
    $activity = Activity::query()->where('subject_id', $post->getKey())->firstOrFail();
    $viewer = TestAdmin::query()->create(['name' => 'Viewer', 'email' => 'gone@example.test']);
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    Gate::define('viewMoonTrailArchive', static fn (): bool => true);
    $this->actingAs($viewer, MoonShineAuth::getGuardName())->withoutMiddleware();
    $post->forceDelete();
    $this->get(route('moonshine.moontrail.diff', ['activity' => $activity->id]))->assertNotFound();
    $activity->update(['subject_type' => 'unmapped-type']);
    $this->get(route('moonshine.moontrail.diff', ['activity' => $activity->id]))->assertNotFound();
});

it('rejects a record with an identical subject id from a different connection', function (): void {
    $post = TestPost::query()->create(['name' => 'Allowed origin']);
    $viewer = TestAdmin::query()->create(['name' => 'Viewer', 'email' => 'connection@example.test']);
    $this->actingAs($viewer, MoonShineAuth::getGuardName());
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    config()->set('database.connections.other', config('database.connections.testing'));
    $raw = new MoonTrailActivity([
        'id' => 999, 'subject_type' => $post->getMorphClass(), 'subject_id' => $post->getKey(),
    ]);
    $raw->setConnection('other');
    $record = new DatabaseActivityAdapter($raw);

    expect(app(ActivityAuthorizationResolver::class)->canView($record))->toBeFalse();
});

it('cannot select another subjects version for an authorized timeline', function (): void {
    $first = TestPost::query()->create(['name' => 'First']);
    $second = TestPost::query()->create(['name' => 'Second']);
    $viewer = TestAdmin::query()->create(['name' => 'Viewer', 'email' => 'timeline@example.test']);
    $this->actingAs($viewer, MoonShineAuth::getGuardName());
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    $version = $second->versions()->firstOrFail();

    expect(fn () => app(RecordAuthorizationResolver::class)->version($version->id, $first))
        ->toThrow(AuthorizationException::class);
});

it('uses the same missing presentation for denied and absent Livewire details', function (): void {
    config()->set('moontrail.ui_adapter', 'livewire');
    config()->set('moontrail.auth_guard', 'web');
    $post = TestPost::query()->create(['name' => 'Private modal fixture']);
    $activity = Activity::query()->where('subject_id', $post->getKey())->firstOrFail();
    $viewer = TestAdmin::query()->create(['name' => 'Viewer', 'email' => 'modal@example.test']);
    $this->actingAs($viewer, 'web');

    foreach ([ActivityDetailModal::class, ActivityDiffModal::class] as $component) {
        Livewire::test($component)->call('open', $activity->id)
            ->assertSee(__('moontrail::ui.no_records_found'))->assertDontSee('Private modal fixture');
        Livewire::test($component)->call('open', 999999)
            ->assertSee(__('moontrail::ui.no_records_found'))->assertDontSee('Private modal fixture');
    }
});

it('does not call the payload read adapter before subject permission is granted', function (): void {
    $post = TestPost::query()->create(['name' => 'Identity only']);
    $activity = Activity::query()->where('subject_id', $post->getKey())->firstOrFail();
    $viewer = TestAdmin::query()->create(['name' => 'Viewer', 'email' => 'identity@example.test']);
    $this->actingAs($viewer, MoonShineAuth::getGuardName());
    Gate::policy(TestPost::class, RecordViewAnyOnlyPolicy::class);
    $query = Mockery::mock(ScopedActivityQueryContract::class);
    $query->shouldReceive('modelClass')->once()->andReturn(Activity::class);
    $query->shouldNotReceive('find');

    expect(app(ActivityAuthorizationResolver::class)->find($query, $activity->id))->toBeNull();
});

final class RecordOwnerPolicy
{
    public function view(TestAdmin $user, TestPost $model): bool
    {
        return $user->email === $model->email;
    }
}

final class RecordViewAnyOnlyPolicy
{
    public function viewAny(TestAdmin $user): bool
    {
        return $user->exists;
    }
}

final class RecordViewerOnlyPolicy
{
    public function view(TestAdmin $user, TestPost $model): bool
    {
        return $user->exists && $model->exists;
    }
}
