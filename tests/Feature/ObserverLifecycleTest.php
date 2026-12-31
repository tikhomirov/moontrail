<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use MoonShine\MoonTrail\Contracts\ActivityLoggerContract;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\MoonTrailObserver;
use MoonShine\MoonTrail\MoonTrailServiceProvider;
use MoonShine\MoonTrail\Support\ActivityRuntime;
use MoonShine\MoonTrail\Tests\Fixtures\AllowRollbackPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use MoonShine\MoonTrail\Traits\HasMoonTrailVersioning;
use MoonShine\MoonTrail\Versioning\RollbackService;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;

class LifecycleVersionPost extends Model
{
    use HasMoonTrailVersioning;
    use SoftDeletes;

    protected $table = 'test_posts';

    protected $fillable = ['name', 'body'];
}

it('registers a versioning trait and configured model only once across provider repeats and reboots', function (): void {
    config(['moontrail.auto_track_models' => [LifecycleVersionPost::class], 'moontrail.tracked_models' => [LifecycleVersionPost::class]]);
    $provider = new MoonTrailServiceProvider(app());
    (new ReflectionMethod($provider, 'registerAutoTracking'))->invoke($provider);
    (new ReflectionMethod($provider, 'registerAutoTracking'))->invoke($provider);
    $post = LifecycleVersionPost::query()->create(['name' => 'created']);
    expect($post->versions()->count())->toBe(1);
    LifecycleVersionPost::clearBootedModels();
    $post = LifecycleVersionPost::query()->findOrFail($post->id);
    $post->update(['name' => 'updated']);
    expect($post->versions()->count())->toBe(2);
    LifecycleVersionPost::flushEventListeners();
    $post->update(['name' => 'after flush']);
    expect($post->versions()->count())->toBe(3);
});

it('records restore as one semantic audit event but preserves ordinary explicit updates', function (): void {
    $post = TestPost::query()->create(['name' => 'created']);
    $post->delete();
    $post->name = 'restored name';
    $post->restore();
    expect($post->versions()->reorder('version')->pluck('event')->all())->toBe(['created', 'deleted', 'restored']);
    expect(Activity::query()->where('subject_type', $post->getMorphClass())->where('subject_id', $post->id)->orderBy('id')->pluck('event')->all())->toBe(['created', 'deleted', 'restored']);
    $post->update(['name' => 'independent update']);
    expect($post->versions()->count())->toBe(4);
});

it('does not partially switch the effective application driver when config mutates mid-request', function (): void {
    $logger = app(ActivityLoggerContract::class);
    $query = app(ActivityQueryContract::class);
    $runtime = app(ActivityRuntime::class);
    config(['moontrail.activity_logger' => 'database']);
    expect(app(ActivityRuntime::class)->resolvedDriver)->toBe($runtime->resolvedDriver)
        ->and(app(ActivityLoggerContract::class))->toBe($logger)
        ->and(app(ActivityQueryContract::class))->toBe($query);
});

it('keeps rollback-specific suppression on one subject and not sibling writes or fibers', function (): void {
    $first = TestPost::query()->create(['name' => 'first']);
    $second = TestPost::query()->create(['name' => 'second']);
    $first->update(['name' => 'changed']);
    // A real listener-side sibling update during the subject save must remain tracked.
    TestPost::saving(static function (Model $model) use ($first, $second): void {
        if ($model->getKey() === $first->getKey() && $model->name === 'first') {
            $second->update(['name' => 'sibling during rollback']);
        }
    });
    $this->actingAsRecordViewer();
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    config(['moontrail.rollback.validation' => 'none']);
    app(RollbackService::class)->rollback($first, 1);
    expect($first->versions()->count())->toBe(3)->and($second->versions()->count())->toBe(2);
    $fiber = new Fiber(static function () use ($first): void {
        MoonTrailObserver::withoutTracking(static function () use ($first): void {
            Fiber::suspend();
            $first->update(['name' => 'fiber ignored']);
        });
    });
    $fiber->start();
    $second->update(['name' => 'main tracked']);
    $fiber->resume();
    expect($second->versions()->count())->toBe(3)->and($first->versions()->count())->toBe(3);
});

final class LifecycleDirectSpatiePost extends TestPost
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    public function shouldMoonTrailLogActivity(): bool
    {
        return true;
    }
}

it('keeps one effective writer for a package Spatie trait across driver application snapshots', function (string $driver): void {
    config(['moontrail.activity_logger' => $driver]);
    restartMoonTrailRuntimeFixture();
    $post = LifecycleDirectSpatiePost::query()->create(['name' => 'created']);
    $post->update(['name' => 'updated']);
    $post->delete();
    $post->name = 'restored';
    $post->restore();
    expect($post->versions()->reorder('version')->pluck('event')->all())->toBe(['created', 'updated', 'deleted', 'restored']);
    $spatie = Activity::query()->where('subject_type', $post->getMorphClass())->where('subject_id', $post->id)->orderBy('id')->pluck('event')->all();
    $native = DB::table('moontrail_activity_log')->where('subject_type', $post->getMorphClass())->where('subject_id', $post->id)->orderBy('id')->pluck('event')->all();
    $expected = ['created', 'updated', 'deleted', 'restored'];
    expect($spatie)->toBe($driver === 'spatie' ? $expected : [])->and($native)->toBe($driver === 'database' ? $expected : []);
    $last = $post->versions()->firstOrFail();
    expect($last->getAttribute('activity_provenance')['status'])->toBe(match ($driver) {
        'spatie' => 'external_unverified', 'database' => 'recorded', default => 'disabled'
    });
})->with(['spatie', 'database', 'none']);

it('deduplicates stock Spatie trait callbacks after Eloquent boot reset and survives model and activity listener flush', function (): void {
    $post = LifecycleDirectSpatiePost::query()->create(['name' => 'created']);
    LifecycleDirectSpatiePost::clearBootedModels();
    $post = LifecycleDirectSpatiePost::query()->findOrFail($post->id);
    $post->update(['name' => 'after clear']);
    expect($post->versions()->count())->toBe(2)
        ->and(Activity::query()->where('subject_type', $post->getMorphClass())->where('subject_id', $post->id)->count())->toBe(2);
    LifecycleDirectSpatiePost::flushEventListeners();
    Activity::flushEventListeners();
    // Existing instance: no independent hook remains, so observer writes exact owned activity.
    $post->update(['name' => 'after flush']);
    expect($post->versions()->count())->toBe(3)
        ->and(Activity::query()->where('subject_type', $post->getMorphClass())->where('subject_id', $post->id)->count())->toBe(3)
        ->and($post->versions()->firstOrFail()->getAttribute('activity_provenance')['status'])->toBe('recorded');
    // Newly hydrated instance reattaches upstream stock hooks once, with original log options.
    $post = LifecycleDirectSpatiePost::query()->findOrFail($post->id);
    $post->update(['name' => 'after hydration']);
    expect($post->versions()->count())->toBe(4)
        ->and(Activity::query()->where('subject_type', $post->getMorphClass())->where('subject_id', $post->id)->count())->toBe(4)
        ->and($post->versions()->firstOrFail()->getAttribute('activity_provenance')['status'])->toBe('external_unverified');
});

it('reattaches package observer on application dispatcher replacement with inherited configured model', function (): void {
    config(['moontrail.auto_track_models' => [LifecycleVersionPost::class], 'moontrail.tracked_models' => [LifecycleVersionPost::class]]);
    $post = LifecycleVersionPost::query()->create(['name' => 'created']);
    $old = Model::getEventDispatcher();
    $replacement = new Dispatcher(app());

    try {
        app()->instance('events', $replacement);
        Model::setEventDispatcher($replacement);
        $post->update(['name' => 'after replacement']);
        expect($post->versions()->count())->toBe(2);
    } finally {
        app()->instance('events', $old);
        Model::setEventDispatcher($old);
    }
});

it('does not drop direct independent update or leave a stale restore marker after cancellation', function (): void {
    $post = TestPost::query()->create(['name' => 'created']);
    $post->delete();
    TestPost::saving(static fn (Model $candidate): ?bool => $candidate->getKey() === $post->getKey() && $candidate->name === 'cancel' ? false : null);
    $post->name = 'cancel';
    expect($post->restore())->toBeFalse();
    $post->name = 'ordinary update';
    $post->save();
    expect($post->versions()->reorder('version')->pluck('event')->all())->toBe(['created', 'deleted', 'updated']);
});

it('preserves independent saves inside restoring and updated callbacks without duplicate outer restore event', function (): void {
    $post = TestPost::query()->create(['name' => 'created', 'body' => 'before']);
    $post->delete();
    $inside = false;
    TestPost::restoring(static function (Model $candidate) use ($post): void {
        if ($candidate->getKey() === $post->getKey()) {
            $candidate->update(['body' => 'independent before restore']);
        }
    });
    TestPost::updated(static function (Model $candidate) use ($post, &$inside): void {
        if ($candidate->getKey() === $post->getKey() && $candidate->getRawOriginal('deleted_at') !== null && $candidate->deleted_at === null && ! $inside) {
            $inside = true;
            $candidate->update(['body' => 'independent inside update']);
        }
    });
    $post->restore();
    expect($post->versions()->reorder('version')->pluck('event')->all())->toBe(['created', 'deleted', 'updated', 'updated', 'restored']);
    expect(Activity::query()->where('subject_type', $post->getMorphClass())->where('subject_id', $post->id)->orderBy('id')->pluck('event')->all())->toBe(['created', 'deleted', 'updated', 'updated', 'restored']);
});

it('matches a fresh instance of the same rollback identity, restores nested state and never suppresses a sibling', function (): void {
    $first = TestPost::query()->create(['name' => 'first']);
    $second = TestPost::query()->create(['name' => 'second']);
    expect(function () use ($first, $second): void {
        MoonTrailObserver::withoutTrackingFor($first, static function () use ($first, $second): never {
            MoonTrailObserver::withoutTrackingFor($first->fresh(), static function () use ($first, $second): void {
                $first->fresh()->update(['name' => 'same identity suppressed']);
                $second->update(['name' => 'sibling tracked']);
            });

            throw new RuntimeException('fixture exception');
        });
    })->toThrow(RuntimeException::class, 'fixture exception');
    expect($first->versions()->count())->toBe(1)->and($second->versions()->count())->toBe(2)
        ->and(MoonTrailObserver::isSuspended())->toBeFalse();
    $first->fresh()->update(['name' => 'after exception']);
    expect($first->versions()->count())->toBe(2);
});

class LifecycleConfigBase extends Model
{
    protected $table = 'test_posts';

    protected $fillable = ['name'];

    public function versions(): MorphMany
    {
        return $this->morphMany(ModelVersion::class, 'versionable');
    }
}
final class LifecycleConfigChild extends LifecycleConfigBase {}

it('tracks an inherited config-only model exactly once even after model listeners are flushed', function (): void {
    config(['moontrail.auto_track_models' => [LifecycleConfigBase::class, LifecycleConfigChild::class], 'moontrail.tracked_models' => [LifecycleConfigChild::class]]);
    $post = LifecycleConfigChild::query()->create(['name' => 'created']);
    expect($post->versions()->count())->toBe(1);
    LifecycleConfigChild::flushEventListeners();
    $post->update(['name' => 'after flush']);
    expect($post->versions()->count())->toBe(2)
        ->and(Activity::query()->where('subject_type', $post->getMorphClass())->where('subject_id', $post->id)->count())->toBe(2);
});

final class LifecycleExplicitEventsPost extends TestPost
{
    use LogsActivity;

    protected static $recordEvents = ['created', 'updating', 'updated'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable();
    }
}

it('preserves distinct stock Spatie capture and explicit updating callbacks after reboot', function (): void {
    $post = LifecycleExplicitEventsPost::query()->create(['name' => 'created']);
    LifecycleExplicitEventsPost::clearBootedModels();
    $post = LifecycleExplicitEventsPost::query()->findOrFail($post->id);
    $listeners = Model::getEventDispatcher()->getRawListeners()['eloquent.updating: ' . LifecycleExplicitEventsPost::class] ?? [];
    // One explicit updating event and one original-values capture for updated.
    expect($listeners)->toHaveCount(2);
    $post->update(['name' => 'changed']);
    expect(Activity::query()->where('subject_type', $post->getMorphClass())->where('subject_id', $post->id)->orderBy('id')->pluck('event')->all())->toBe(['created', 'updating', 'updated']);
    expect($post->versions()->reorder('version')->pluck('event')->all())->toBe(['created', 'updated']);
});

it('does not carry trusted suspension across application container lifecycles', function (): void {
    $active = Container::getInstance();
    $replacement = new Container;

    try {
        MoonTrailObserver::suspend();
        Container::setInstance($replacement);
        expect(MoonTrailObserver::isSuspended())->toBeFalse();
        Container::setInstance($active);
        expect(MoonTrailObserver::isSuspended())->toBeTrue();
    } finally {
        Container::setInstance($active);
        MoonTrailObserver::resume();
    }
});

it('does not access either activity store for none-mode reads, links or explicit maintenance commands', function (): void {
    config(['moontrail.activity_logger' => 'none']);
    restartMoonTrailRuntimeFixture();
    $post = TestPost::query()->create(['name' => 'version only']);
    $queries = 0;
    DB::listen(static function ($event) use (&$queries): void {
        if (str_contains($event->sql, 'activity_log')) {
            $queries++;
        }
    });
    expect(app(ActivityQueryContract::class)->stats()['total'])->toBe(0)
        ->and(app(ActivityQueryContract::class)->find(1))->toBeNull()
        ->and($post->versions()->firstOrFail()->activity)->toBeNull();
    $this->artisan('moontrail:prune', ['--activity-only' => true, '--days' => 1])->assertExitCode(0);
    $this->artisan('moontrail:optimize-activity-indexes', ['--check' => true])->assertExitCode(0);
    expect($queries)->toBe(0);
});

final class LifecycleInternalSpatieActivity extends Activity {}

it('never audits internal records even when mistakenly tracked or explicitly observed', function (string $driver, string $registration): void {
    config(['moontrail.activity_logger' => $driver]);
    restartMoonTrailRuntimeFixture();
    $internal = [MoonTrailActivity::class, Activity::class, ModelVersion::class];

    if ($registration === 'manual') {
        foreach ($internal as $model) {
            $model::observe(MoonTrailObserver::class);
        }
    } else {
        config(['moontrail.' . $registration => $internal]);
    }

    // Stop any regression at four attempted writes; never permit unbounded recursion.
    $attempts = 0;
    $limit = static function () use (&$attempts): ?bool {
        return ++$attempts > 3 ? false : null;
    };
    MoonTrailActivity::creating($limit);
    Activity::creating($limit);
    $post = TestPost::query()->create(['name' => 'ordinary subject']);
    expect($post->versions()->count())->toBe(1)
        ->and($attempts)->toBe($driver === 'none' ? 0 : 1)
        ->and(DB::table('moontrail_activity_log')->count())->toBe($driver === 'database' ? 1 : 0)
        ->and(DB::table('activity_log')->count())->toBe($driver === 'spatie' ? 1 : 0);

    // Updating or deleting an archived version cannot itself produce an audit record.
    $version = $post->versions()->firstOrFail();
    $version->update(['event' => 'updated']);
    $version->delete();
    expect($attempts)->toBe($driver === 'none' ? 0 : 1);
})->with(['database', 'spatie', 'none'])->with(['auto_track_models', 'tracked_models', 'manual']);

it('excludes subclasses of internal Spatie activity without disabling legitimate subject tracking', function (string $driver): void {
    config(['moontrail.activity_logger' => $driver]);
    restartMoonTrailRuntimeFixture();
    config(['moontrail.auto_track_models' => [Activity::class, LifecycleInternalSpatieActivity::class, LifecycleConfigBase::class]]);
    $attempts = 0;
    $limit = static function () use (&$attempts): ?bool {
        return ++$attempts > 3 ? false : null;
    };
    MoonTrailActivity::creating($limit);
    Activity::creating($limit);
    $post = LifecycleConfigChild::query()->create(['name' => 'legitimate inherited subject']);
    expect($post->versions()->count())->toBe(1)->and($attempts)->toBe(1);
    $activity = new LifecycleInternalSpatieActivity;
    $activity->setTable('activity_log');
    $activity->forceFill([
        'log_name'     => 'default', 'description' => 'synthetic archive',
        'subject_type' => $post->getMorphClass(), 'subject_id' => $post->getKey(),
        'event'        => 'created', 'properties' => [],
    ]);
    expect($activity->save())->toBeTrue();
    $activity->update(['description' => 'edited archive']);
    $activity->delete();
    expect($attempts)->toBe(1)
        ->and(DB::table('moontrail_activity_log')->count())->toBe($driver === 'database' ? 1 : 0)
        ->and(DB::table('activity_log')->count())->toBe($driver === 'spatie' ? 1 : 0);
})->with(['database', 'spatie']);
