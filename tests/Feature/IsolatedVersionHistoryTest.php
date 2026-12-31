<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityTimeline as LivewireTimeline;
use MoonShine\MoonTrail\Components\ActivityTimeline;
use MoonShine\MoonTrail\Contracts\ActivityLoggerContract;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Support\ActivityDetailPresenter;
use MoonShine\MoonTrail\Support\ActivityScopeResolver;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;
use MoonShine\MoonTrail\Tests\Fixtures\AllowRollbackPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\TestAdmin;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use MoonShine\MoonTrail\Tests\Fixtures\TestPostResource;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->actingAsRecordViewer();
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    config()->set('moontrail.isolated_log_names', ['private']);
    // Explicit isolated log access is not reliable proof of a version's origin.
    Gate::define('viewMoonTrailIsolatedLog', static fn (): bool => true);
});

final class FailingPrivateActivityLogger implements ActivityLoggerContract
{
    public bool $private = false;

    public int $failures = 0;

    public function log(Model $model, string $event, array $data = []): ?int
    {
        if ($this->private) {
            $this->failures++;

            throw new RuntimeException('Synthetic private activity logger failure');
        }

        return Activity::query()->create([
            'subject_type' => $model->getMorphClass(),
            'subject_id'   => $model->getKey(),
            'event'        => $event,
            'log_name'     => 'public',
            'description'  => 'Public activity fixture',
            'properties'   => $data,
        ])->id;
    }
}

it('blocks actual observer snapshots when private logging fails even if the fallback link is public', function (bool $priorPublic): void {
    $logger = new FailingPrivateActivityLogger;
    app()->instance(ActivityLoggerContract::class, $logger);
    $logger->private = ! $priorPublic;

    $post = TestPost::query()->create(['name' => $priorPublic ? 'Public initial' : 'PRIVATE_OBSERVER_SNAPSHOT']);
    $public = Activity::query()->where('subject_id', $post->id)->first();

    if ($priorPublic) {
        expect($public)->not->toBeNull();
        $logger->private = true;
        $post->update(['name' => 'PRIVATE_OBSERVER_SNAPSHOT']);
    }

    $version = $post->versions()->latest('version')->firstOrFail();
    expect($logger->failures)->toBe(1)
        ->and($version->snapshot['name'])->toBe('PRIVATE_OBSERVER_SNAPSHOT')
        ->and($version->activity_id)->toBeNull()->and($version->getAttribute('activity_provenance')['status'])->toBe('failed');

    $records = app(RecordAuthorizationResolver::class);
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(fn () => $records->version($version->id))->toThrow(AuthorizationException::class);
    expect(fn () => $records->versions($post))->toThrow(AuthorizationException::class);
    $this->withoutMiddleware()->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $version->id])->assertNotFound();
    expect(collect(DB::getQueryLog())->contains(fn (array $entry): bool => str_contains($entry['query'], 'model_versions')))->toBeFalse();
    DB::disableQueryLog();
    expect($post->fresh()?->name)->toBe('PRIVATE_OBSERVER_SNAPSHOT');
})->with([false, true]);

it('withholds all ambiguous legacy version metadata and payloads while activity-only access remains valid', function (): void {
    DB::table('test_posts')->insert([['id' => 100, 'name' => 'Current'], ['id' => 101, 'name' => 'Other']]);
    $post = TestPost::query()->findOrFail(100);
    $public = Activity::query()->create([
        'subject_type' => TestPost::class, 'subject_id' => 100, 'log_name' => 'public',
        'description'  => 'PUBLIC_ACTIVITY_MARKER', 'event' => 'updated',
        'properties'   => ['old' => ['name' => 'A'], 'attributes' => ['name' => 'B']],
    ]);
    $private = Activity::query()->create([
        'subject_type' => TestPost::class, 'subject_id' => 100, 'log_name' => 'private',
        'description'  => 'PRIVATE_ACTIVITY_MARKER', 'event' => 'updated',
        'properties'   => ['old' => ['name' => 'A'], 'attributes' => ['name' => 'B']],
    ]);
    $wrongSubject = Activity::query()->create([
        'subject_type' => TestPost::class, 'subject_id' => 101, 'log_name' => 'public',
        'description'  => 'Unrelated activity', 'event' => 'updated',
    ]);
    $legacy = [];

    foreach ([null, 999999, $public->id, $wrongSubject->id, $private->id] as $i => $link) {
        $legacy[] = ModelVersion::query()->create([
            'versionable_type' => TestPost::class, 'versionable_id' => 100,
            'version'          => 91 + $i, 'snapshot' => ['name' => 'LEGACY_PAYLOAD_' . $i],
            'activity_id'      => $link, 'event' => 'updated',
        ]);
    }

    $records = app(RecordAuthorizationResolver::class);
    $resource = app(TestPostResource::class);
    $resource->setItem($post);
    $this->allowDiscoveryFixtures();
    // Restore explicit rollback grant after enabling the ordinary fixture policies.
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);

    DB::enableQueryLog();
    DB::flushQueryLog();
    $timelineHtml = (string) ActivityTimeline::make('History', $resource)->render();
    $presetHtml = (string) ActivityTimeline::make('History')->setVersions($legacy, $post)->render();
    $presenter = app(ActivityDetailPresenter::class);
    $history = $presenter->historyData($public);
    $presenterHtml = (string) $history['timeline']->render();

    foreach ([$timelineHtml, $presetHtml, $presenterHtml] as $html) {
        expect($html)->toContain(__('moontrail::ui.version_history_unavailable'))
            ->not->toContain(__('moontrail::ui.no_history'), '#91', '#95', 'LEGACY_PAYLOAD_', 'activityLogDiff(');
    }

    expect(fn () => $records->versions($post)->count())->toThrow(AuthorizationException::class);

    foreach ($legacy as $version) {
        expect(fn () => $records->version($version->id, $post))->toThrow(AuthorizationException::class);
        $this->withoutMiddleware()->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $version->id])->assertNotFound();
    }
    $this->get(route('moonshine.moontrail.diff', ['activity' => $public->id]))->assertOk();
    $this->get(route('moonshine.moontrail.diff', ['activity' => $private->id]))->assertOk();
    expect(app(ActivityScopeResolver::class)->read($post)->stats()['total'])->toBe(1)
        ->and(app(ActivityScopeResolver::class)->read($post, 'private')->stats()['total'])->toBe(1);

    config()->set('moontrail.ui_adapter', 'livewire');
    $this->actingAs(TestAdmin::query()->firstOrFail(), 'web');
    $component = Livewire::test(LivewireTimeline::class, ['model' => $post])
        ->assertSee(__('moontrail::ui.version_history_unavailable'))
        ->assertDontSee(__('moontrail::ui.timeline_total_snapshots', ['count' => 0]))
        ->assertDontSee(__('moontrail::ui.timeline_no_snapshots'))
        ->assertDontSee('#91')->assertDontSee('#95')->assertDontSee('LEGACY_PAYLOAD_')
        ->assertSet('confirmation', null)->assertSet('selectedVersionId', null);
    $component->call('selectVersion', $legacy[0]->id)->assertForbidden();
    Livewire::test(LivewireTimeline::class, ['model' => $post])->call('promptRollback')->assertForbidden();
    Livewire::test(LivewireTimeline::class, ['model' => $post])->call('rollback')->assertForbidden();
    expect(collect(DB::getQueryLog())->contains(fn (array $entry): bool => str_contains($entry['query'], 'model_versions')))->toBeFalse();
    DB::disableQueryLog();

    // Raw programmatic host APIs still expose their trusted version history.
    expect(ModelVersion::query()->where('versionable_id', $post->getKey())->count())->toBe(5)
        ->and(ModelVersion::query()->where('versionable_id', $post->getKey())->where('version', 91)->first()?->snapshot['name'])->toBe('LEGACY_PAYLOAD_0');
});

it('preserves ordinary version selection and rollback without isolation and clears previously selected metadata when isolation returns', function (): void {
    config()->set('moontrail.isolated_log_names', []);
    $post = TestPost::query()->create(['name' => 'Ordinary initial']);
    $post->update(['name' => 'Ordinary latest']);
    $first = $post->versions()->where('version', 1)->firstOrFail();
    $records = app(RecordAuthorizationResolver::class);
    expect($records->version($first->id)->snapshot['name'])->toBe('Ordinary initial')
        ->and($records->versions($post)->max('version'))->toBe(2);

    config()->set('moontrail.ui_adapter', 'livewire');
    $this->actingAs(TestAdmin::query()->firstOrFail(), 'web');
    $this->withSession([]);
    $component = Livewire::test(LivewireTimeline::class, ['model' => $post])
        ->assertSee('#1')->assertSee('#2')->assertDontSee(__('moontrail::ui.version_history_unavailable'))
        ->call('selectVersion', $first->id)->assertSee('Ordinary initial')
        ->assertSet('confirmation', null)->assertSet('selectedVersionId', $first->id)
        ->call('promptRollback')->assertSet('confirmingRollback', true);

    config()->set('moontrail.isolated_log_names', ['private']);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $component->call('$refresh')->assertSee(__('moontrail::ui.version_history_unavailable'))
        ->assertDontSee('Ordinary initial')->assertDontSee('#1')->assertDontSee('#2')
        ->assertSet('selectedVersionId', null)->assertSet('confirmation', null)
        ->assertSet('confirmingRollback', false)->assertSet('confirmingRollback', false);
    expect(collect(DB::getQueryLog())->contains(fn (array $entry): bool => str_contains($entry['query'], 'model_versions')))->toBeFalse();
    DB::disableQueryLog();

    config()->set('moontrail.ui_adapter', 'moonshine');
    $this->actingAs(TestAdmin::query()->firstOrFail(), MoonShineAuth::getGuardName());
    $this->withoutMiddleware()->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $first->id])->assertNotFound();
    expect($post->fresh()?->name)->toBe('Ordinary latest');

    config()->set('moontrail.isolated_log_names', []);
    $confirmation = $this->withSession([])->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $first->id])->assertOk()->json('confirmation');
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $first->id, 'confirmation' => $confirmation])->assertRedirect();
    expect($post->fresh()?->name)->toBe('Ordinary initial');
});
