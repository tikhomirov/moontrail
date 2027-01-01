<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityTimeline;
use MoonShine\MoonTrail\Contracts\ActivityLoggerContract;
use MoonShine\MoonTrail\Logging\DatabaseActivityLogger;
use MoonShine\MoonTrail\Logging\NullActivityLogger;
use MoonShine\MoonTrail\Logging\SpatieActivityLogger;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\MoonTrailObserver;
use MoonShine\MoonTrail\Support\OwnedActivitySchema;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;
use MoonShine\MoonTrail\Tests\Fixtures\AllowRollbackPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\TestAdmin;
use MoonShine\MoonTrail\Tests\Fixtures\TestCustomActivity;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use MoonShine\MoonTrail\Versioning\VersionManager;
use Spatie\Activitylog\ActivityLogStatus;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;

it('never associates a direct intentional version with an earlier unrelated activity', function (): void {
    $post = TestPost::query()->create(['name' => 'Original']);
    $previous = Activity::query()->where('subject_id', $post->id)->latest('id')->firstOrFail();
    $version = app(VersionManager::class)->createVersion($post, 'updated');
    expect($version->activity_id)->toBeNull()->and($previous->exists)->toBeTrue();
});

it('rolls back owned activity persistence when its paired version append is vetoed', function (): void {
    $post = TestPost::query()->create(['name' => 'Original']);
    $count = Activity::query()->where('subject_id', $post->id)->count();
    $high = $post->currentVersionNumber();
    ModelVersion::creating(static fn (): bool => false);
    $post->update(['name' => 'Changed']);
    // The host save occurred outside a host transaction; only the audit pair is atomic.
    expect($post->fresh()->name)->toBe('Changed')->and($post->currentVersionNumber())->toBe($high)
        ->and(Activity::query()->where('subject_id', $post->id)->count())->toBe($count);
});

function provenanceFixture(string $driver = 'spatie'): array
{
    config(['moontrail.activity_logger' => $driver]);
    restartMoonTrailRuntimeFixture();

    if ($driver === 'database') {
        app()->instance(ActivityLoggerContract::class, new DatabaseActivityLogger);
    }
    $thisTest = test();
    $thisTest->actingAsRecordViewer();
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    $thisTest->withoutMiddleware()->withSession([]);
    $post = TestPost::query()->create(['name' => 'Original']);
    $post->update(['name' => 'Changed']);

    return [$post, $post->versions()->where('version', 1)->firstOrFail()];
}

it('records exact owned correlation and only exposes a version-bound diff for the persisted row', function (string $driver): void {
    [$post, $version] = provenanceFixture($driver);
    $activityClass = $driver === 'database' ? MoonTrailActivity::class : Activity::class;
    $activity = $activityClass::query()->findOrFail($version->activity_id);
    $proof = $version->getAttribute('activity_provenance');
    expect($proof['status'])->toBe('recorded')->and($proof['driver'])->toBe($driver)
        ->and($proof['correlation'])->toBe($activity->getRawOriginal('moontrail_correlation'))
        ->and($version->getRawOriginal('activity_correlation'))->toBe($proof['correlation'])
        ->and($activity->getRawOriginal('moontrail_version_binding'))->toBe($proof['binding'])
        ->and($version->toArray())->not->toHaveKey('activity_provenance')->not->toHaveKey('activity_correlation');
    $this->get(route('moonshine.moontrail.version.diff', ['version' => $version->id]))->assertOk();
    $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $version->id])->assertOk();
    $version->update(['activity_id' => $post->versions()->where('version', 2)->firstOrFail()->activity_id]);
    $this->get(route('moonshine.moontrail.version.diff', ['version' => $version->id]))->assertNotFound();
    $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $version->id])->assertNotFound();
})->with(['spatie', 'database']);

it('denies a previously valid version link and rollback after the activity changes or disappears', function (string $change): void {
    [$post, $version] = provenanceFixture();
    $activity = Activity::query()->findOrFail($version->activity_id);
    $token = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $version->id])->assertOk()->json('confirmation');
    $row = $activity->getRawOriginal();
    match ($change) {
        'log'         => $activity->update(['log_name' => 'Default']),
        'event'       => $activity->update(['event' => 'UPDATED']),
        'subject'     => $activity->update(['subject_id' => $post->id + 1]),
        'correlation' => $activity->forceFill(['moontrail_correlation' => bin2hex(random_bytes(32))])->save(),
        'claim'       => $activity->forceFill(['moontrail_version_binding' => str_repeat('0', 64)])->save(),
        'properties'  => $activity->update(['properties' => ['attributes' => ['name' => 'Unrelated changed payload']]]),
        'pruned'      => $activity->delete(),
        'reused'      => (function () use ($activity, $row): void {
            $activity->delete();
            $row['moontrail_correlation'] = bin2hex(random_bytes(32));
            DB::table('activity_log')->insert($row);
        })(),
        'driver' => (function (): void {
            config(['moontrail.activity_logger' => 'none']);
            restartMoonTrailRuntimeFixture();
        })(),
        'activity-model' => config(['activitylog.activity_model' => TestCustomActivity::class]),
    };
    $this->get(route('moonshine.moontrail.version.diff', ['version' => $version->id]))->assertNotFound();
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $version->id, 'confirmation' => $token])->assertNotFound();
    expect($post->fresh()->name)->toBe('Changed');
})->with(['log', 'event', 'subject', 'correlation', 'claim', 'properties', 'pruned', 'reused', 'driver', 'activity-model']);

it('quarantines legacy IDs and unverified external links while preserving authorized snapshot reads', function (): void {
    [$post, $version] = provenanceFixture();
    $activityId = $version->activity_id;
    $legacy = app(VersionManager::class)->createVersion($post, 'updated', $activityId);
    expect($legacy->getAttribute('activity_provenance')['status'])->toBe('external_unverified');
    $version->forceFill(['activity_provenance' => null, 'activity_correlation' => null])->save();

    foreach ([$version, $legacy] as $entry) {
        expect(app(RecordAuthorizationResolver::class)->version($entry->id)->snapshot)->toBeArray();
        $this->get(route('moonshine.moontrail.version.diff', ['version' => $entry->id]))->assertNotFound();
        $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $entry->id])->assertNotFound();
    }
    expect($version->fresh()->activity_id)->toBe($activityId)->and($legacy->fresh()->activity_id)->toBe($activityId);
});

it('allows intentional version-only rollback but never manufactures a latest activity association', function (): void {
    [$post, $version] = provenanceFixture();
    $intentional = app(VersionManager::class)->createVersion($post, 'updated');
    config(['moontrail.auto_track.log_to_activity' => false]);
    $post->update(['name' => 'Later']);
    $disabled = $post->versions()->firstOrFail();
    expect($intentional->getAttribute('activity_provenance')['status'])->toBe('not_requested')
        ->and($disabled->getAttribute('activity_provenance')['status'])->toBe('disabled')->and($disabled->activity_id)->toBeNull();
    $token = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $intentional->id])->assertOk()->json('confirmation');
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $intentional->id, 'confirmation' => $token])->assertRedirect();
    $restored = $post->versions()->firstOrFail();
    expect($restored->is_rollback)->toBeTrue()->and($restored->activity_id)->toBeNull()->and($restored->getAttribute('activity_provenance')['status'])->toBe('not_requested');
});

final class ProvenanceIndependentTraitPost extends TestPost
{
    use LogsActivity;

    public function tapActivity(Activity $activity): void
    {
        $activity->forceFill(['moontrail_correlation' => str_repeat('f', 64), 'moontrail_version_binding' => str_repeat('f', 64)]);
    }
}

it('quarantines independent Spatie trait logs instead of inferring an association or accepting a forged correlation', function (): void {
    $post = ProvenanceIndependentTraitPost::query()->create(['name' => 'Independent']);
    $post->update(['name' => 'Independent changed']);
    $version = $post->versions()->firstOrFail();
    expect($version->getAttribute('activity_provenance')['status'])->toBe('external_unverified')->and($version->activity_id)->toBeNull();
    $activity = Activity::query()->where('subject_type', $post->getMorphClass())->latest('id')->firstOrFail();
    expect($activity->getRawOriginal('moontrail_correlation'))->toBeNull()->and($activity->getRawOriginal('moontrail_version_binding'))->toBeNull();
});

it('distinguishes disabled native driver, disabled Spatie status and custom logger IDs', function (string $mode): void {
    switch ($mode) {
        case 'none':
            app()->instance(ActivityLoggerContract::class, new NullActivityLogger);
            break;
        case 'spatie-disabled':
            app(ActivityLogStatus::class)->disable();
            break;
        case 'custom':
            app()->instance(ActivityLoggerContract::class, new class implements ActivityLoggerContract
            {
                public function log(Model $model, string $event, array $data = []): int
                {
                    return 123456;
                }
            });
            break;
    }

    try {
        $post = TestPost::query()->create(['name' => 'Explicit outcome']);
        $version = $post->versions()->firstOrFail();
        expect($version->getAttribute('activity_provenance')['status'])->toBe($mode === 'custom' ? 'external_unverified' : 'disabled')
            ->and($version->activity_id)->toBe($mode === 'custom' ? 123456 : null)
            ->and($version->getRawOriginal('activity_correlation'))->toBeNull();
    } finally {
        if ($mode === 'spatie-disabled') {
            app(ActivityLogStatus::class)->enable();
        }
    }
})->with(['none', 'spatie-disabled', 'custom']);

it('does not reattach a copied complete provenance to a different version after pruning its original', function (): void {
    [$post, $version] = provenanceFixture();
    $copy = ['activity_id' => $version->activity_id, 'activity_correlation' => $version->getRawOriginal('activity_correlation'), 'activity_provenance' => $version->getAttribute('activity_provenance')];
    $version->delete();
    $current = $post->versions()->firstOrFail();
    $current->forceFill($copy)->save();
    $this->get(route('moonshine.moontrail.version.diff', ['version' => $current->id]))->assertNotFound();
    $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $current->id])->assertNotFound();
});

it('does not expose a rollback control for an unverified selected Livewire version', function (): void {
    [$post, $version] = provenanceFixture();
    $version->forceFill(['activity_provenance' => null, 'activity_correlation' => null])->save();
    config(['moontrail.ui_adapter' => 'livewire']);
    $this->actingAs(TestAdmin::query()->firstOrFail(), 'web');
    Livewire::test(ActivityTimeline::class, ['model' => $post])
        ->call('selectVersion', $version->id)
        ->assertSee(__('moontrail::ui.rollback_version_unavailable'))->assertDontSee(__('moontrail::ui.rollback_to_version', ['version' => 1]))
        ->call('promptRollback')->assertForbidden();
});

it('keeps an actual cross-connection stock-Spatie writer unverified without false atomicity claims', function (): void {
    config(['database.connections.foreign_activity' => config('database.connections.testing')]);
    Schema::connection('foreign_activity')->create('activity_log', static function (Blueprint $table): void {
        $table->id();
        $table->string('log_name')->nullable();
        $table->text('description');
        $table->nullableMorphs('subject', 'subject');
        $table->nullableMorphs('causer', 'causer');
        $table->string('event')->nullable();
        $table->uuid('batch_uuid')->nullable();
        $table->json('properties')->nullable();
        $table->timestamps();
    });
    config(['activitylog.database_connection' => 'foreign_activity']);
    OwnedActivitySchema::prepareSpatie(DB::connection('foreign_activity'));
    $this->actingAsRecordViewer();
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    $this->withoutMiddleware()->withSession([]);
    $post = TestPost::query()->create(['name' => 'Cross-store']);
    $version = $post->versions()->firstOrFail();
    expect($version->getAttribute('activity_provenance')['status'])->toBe('external_unverified')->and($version->activity_id)->not->toBeNull()
        ->and(Activity::query()->whereKey($version->activity_id)->exists())->toBeTrue();
    $this->get(route('moonshine.moontrail.version.diff', ['version' => $version->id]))->assertNotFound();
    $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $version->id])->assertNotFound();
});

it('withholds all version SQL for mixed or malformed isolation configurations even with a recorded public link', function (mixed $isolation): void {
    [$post, $version] = provenanceFixture();
    expect($version->getAttribute('activity_provenance')['status'])->toBe('recorded');
    config(['moontrail.isolated_log_names' => $isolation]);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->get(route('moonshine.moontrail.version.diff', ['version' => $version->id]))->assertNotFound();
    $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $version->id])->assertNotFound();
    expect(collect(DB::getQueryLog())->contains(fn (array $entry): bool => str_contains($entry['query'], 'model_versions')))->toBeFalse();
    DB::disableQueryLog();
})->with([['private'], 'private', [null]]);

it('fails closed for a partially applied version provenance migration and resumes without rewriting prior rows', function (): void {
    [$post, $version] = provenanceFixture();
    Schema::table('model_versions', static function (Blueprint $table): void {
        $table->dropUnique(['activity_correlation']);
    });
    $before = Activity::query()->where('subject_id', $post->id)->count();
    expect(fn () => app(VersionManager::class)->createVersion($post, 'updated'))->toThrow(RuntimeException::class);
    $post->update(['name' => 'Partial migration']);
    expect(Activity::query()->where('subject_id', $post->id)->count())->toBe($before)->and($post->versions()->count())->toBe(2);
    (require __DIR__ . '/../../database/migrations/2026_12_31_000007_add_activity_provenance.php')->up();
    $post->update(['name' => 'Resumed']);
    expect($post->versions()->count())->toBe(3)->and($version->fresh()->getAttribute('activity_provenance'))->toBe($version->getAttribute('activity_provenance'));
});

it('renders a version-bound diff request rather than the mutable raw activity ID', function (): void {
    $unrelated = TestPost::query()->create(['name' => 'Unrelated']);
    // Deliberately offset raw activity IDs from version IDs.
    (new SpatieActivityLogger)->log($unrelated, 'updated', ['attributes' => ['name' => 'extra activity']]);
    [$post, $version] = provenanceFixture();
    expect($version->activity_id)->not->toBe($version->id);
    $component = MoonShine\MoonTrail\Components\ActivityTimeline::make('Provenance history')->setVersions([$version], $post);
    $html = (string) $component->render();
    expect($html)->toContain('activityLogDiff(' . $version->id . ')')->toContain('/moontrail/versions')->not->toContain('activityLogDiff(' . $version->activity_id . ')');
});

it('never binds one owned activity result to a second version even after pruning its original version', function (): void {
    [$post] = provenanceFixture();
    $result = (new SpatieActivityLogger)->write($post, 'updated', ['attributes' => ['name' => 'Changed']]);
    $manager = app(VersionManager::class);
    $first = $manager->recordObservedVersion($post, 'updated', $result);
    $first->delete();
    $before = $post->currentVersionNumber();
    expect(fn () => $manager->recordObservedVersion($post, 'updated', $result))->toThrow(RuntimeException::class);
    expect($post->currentVersionNumber())->toBe($before);
});

it('refuses to associate a stale observed event with a later persisted subject state', function (): void {
    [$post] = provenanceFixture();
    $before = $post->currentVersionNumber();
    $activities = Activity::query()->where('subject_id', $post->id)->count();
    DB::table('test_posts')->where('id', $post->id)->update(['name' => 'Later untracked database state']);
    app(MoonTrailObserver::class)->updated($post);
    expect($post->fresh()->name)->toBe('Later untracked database state')->and($post->currentVersionNumber())->toBe($before)
        ->and(Activity::query()->where('subject_id', $post->id)->count())->toBe($activities);
});
