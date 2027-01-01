<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityDetailModal;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityDiffModal;
use MoonShine\MoonTrail\Contracts\ActivityLoggerContract;
use MoonShine\MoonTrail\Events\ActivityLogged;
use MoonShine\MoonTrail\Events\ModelRollingBack;
use MoonShine\MoonTrail\Exceptions\NoChangesToRollbackException;
use MoonShine\MoonTrail\Logging\DatabaseActivityLogger;
use MoonShine\MoonTrail\Logging\SpatieActivityLogger;
use MoonShine\MoonTrail\Resources\MoonTrailResource;
use MoonShine\MoonTrail\Support\ActivityDetailPresenter;
use MoonShine\MoonTrail\Support\ActivityLogFilterData;
use MoonShine\MoonTrail\Support\ActivityScopeResolver;
use MoonShine\MoonTrail\Support\MoonTrailAuthResolver;
use MoonShine\MoonTrail\Support\MoonTrailLogger;
use MoonShine\MoonTrail\Tests\Fixtures\DenyRollbackPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\RecordViewPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use MoonShine\MoonTrail\Versioning\RollbackConflictClassifier;
use MoonShine\MoonTrail\Versioning\RollbackService;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;

beforeEach(function (): void {
    Schema::table('test_posts', static function (Blueprint $table): void {
        $table->text('prefs')->nullable();
        $table->string('token')->nullable();
        $table->string('hidden_note')->nullable();
        $table->string('excluded_note')->nullable();
    });
    config()->set('moontrail.ui.hidden_fields', ['prefs.private', 'password']);
    config()->set('moontrail.sensitive_hide', ['email']);
    config()->set('moontrail.ui.masked_fields', ['token', 'secret']);
});

class PrivacyFixturePost extends TestPost
{
    protected $fillable = ['name', 'body', 'email', 'password', 'token', 'prefs', 'hidden_note', 'excluded_note'];

    protected $hidden = ['hidden_note'];

    protected $casts = ['id' => 'integer', 'prefs' => 'array'];

    protected function versionExcludedFields(): array
    {
        return ['password', 'remember_token', 'excluded_note'];
    }
}

final class PrivacySpatieTraitPost extends PrivacyFixturePost
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll()->useLogName('PrivateCase')
            ->setDescriptionForEvent(static fn (string $event): string => 'OVERRIDE_SECRET_DESCRIPTION');
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        $activity->log_name = 'public-override';
        $activity->event = 'public-override';
        $activity->unsetRelation('subject');
        $activity->subject_type = TestPost::class;
        $activity->subject_id = 99999;
        $activity->properties = collect([
            'old'        => ['ToKeN' => 'TAP_OLD_SECRET', 'name' => 'Safe old'],
            'attributes' => ['prefs' => ['Private' => 'TAP_NESTED_SECRET', 'safe' => 'tap sibling'], 'name' => 'Safe new'],
            'changed'    => ['secret' => 'TAP_CHANGED_SECRET'],
            'opaque'     => 'TAP_METADATA_SECRET',
        ]);
    }
}

it('omits protected raw JSON and named values from actual observer version and audit writes', function (): void {
    $post = PrivacyFixturePost::query()->create([
        'name'          => 'Safe name',
        'email'         => 'MAIL_SECRET',
        'token'         => 'TOKEN_SECRET',
        'hidden_note'   => 'MODEL_HIDDEN_SECRET',
        'excluded_note' => 'version only excluded',
        'prefs'         => ['Private' => 'NESTED_SECRET', 'safe' => 'safe sibling', 'nullable' => null],
    ]);
    $post->update(['prefs' => ['Private' => 'NEW_NESTED_SECRET', 'safe' => 'changed sibling', 'nullable' => null]]);

    $versions = DB::table('model_versions')->where('versionable_type', $post->getMorphClass())->get();
    $activities = DB::table('activity_log')->where('subject_type', $post->getMorphClass())->get();
    $payload = json_encode([$versions->pluck('snapshot'), $activities->pluck('properties')]);
    expect($payload)->not->toContain('MAIL_SECRET', 'TOKEN_SECRET', 'MODEL_HIDDEN_SECRET', 'NESTED_SECRET')
        ->toContain('safe sibling', 'changed sibling', 'Safe name');
    $snapshot = $post->versions()->latest('version')->firstOrFail()->snapshot;
    expect($snapshot['prefs'])->toBe(['safe' => 'changed sibling', 'nullable' => null])
        ->and($snapshot)->not->toHaveKey('excluded_note');
});

it('sanitizes direct native and Spatie loggers and emits a safe explicit event envelope', function (bool $native): void {
    $post = PrivacyFixturePost::withoutEvents(static fn () => PrivacyFixturePost::query()->create(['name' => 'Safe']));
    $payloads = [];
    Event::listen(ActivityLogged::class, static function (ActivityLogged $event) use (&$payloads): void {
        $payloads[] = $event->payload;
    });
    $logger = $native ? new DatabaseActivityLogger : new SpatieActivityLogger;
    $table = $native ? 'moontrail_activity_log' : 'activity_log';
    $id = $logger->log($post, 'updated', [
        'log_name'    => 'PrivateCase',
        'old'         => ['ToKeN' => 'OLD_SECRET', 'prefs' => '{"Private":"RAW_SECRET","safe":"old sibling"}'],
        'attributes'  => ['hidden_note' => 'HIDDEN_SECRET', 'prefs' => ['Private' => 'NEW_SECRET', 'safe' => 'new sibling']],
        'changed'     => ['secret' => 'CHANGED_SECRET'],
        'causer'      => $post,
        'opaque'      => ['secret' => 'OPAQUE_SECRET'],
        'description' => 'DESCRIPTION_SECRET',
    ]);
    $record = DB::table($table)->find($id);
    expect($record?->log_name)->toBe('PrivateCase');
    $raw = json_encode([$record?->properties, $record?->description, $payloads]);
    expect($raw)->not->toContain('OLD_SECRET', 'RAW_SECRET', 'HIDDEN_SECRET', 'NEW_SECRET', 'CHANGED_SECRET', 'OPAQUE_SECRET', 'DESCRIPTION_SECRET')
        ->toContain('old sibling', 'new sibling');
    expect($payloads[0])->not->toHaveKey('causer')->not->toHaveKey('opaque');
})->with([false, true]);

it('sanitizes the package Spatie trait path after user log option and tap overrides', function (): void {
    $post = PrivacySpatieTraitPost::query()->create(['name' => 'Safe new', 'token' => 'MODEL_SECRET']);
    $raw = DB::table('activity_log')->where('subject_type', $post->getMorphClass())->first();
    expect($raw)->not->toBeNull()->and($raw->log_name)->toBe('PrivateCase');
    $encoded = json_encode([$raw->properties, $raw->description]);
    expect($encoded)->not->toContain('TAP_OLD_SECRET', 'TAP_NESTED_SECRET', 'TAP_CHANGED_SECRET', 'TAP_METADATA_SECRET', 'OVERRIDE_SECRET_DESCRIPTION')
        ->toContain('tap sibling', 'Safe new');
});

it('withholds legacy protected values and untrusted descriptions before producing diffs', function (): void {
    $post = PrivacyFixturePost::withoutEvents(static fn () => PrivacyFixturePost::query()->create(['name' => 'SUBJECT_SECRET_NAME']));
    $record = Activity::query()->create([
        'subject_type' => $post->getMorphClass(),
        'subject_id'   => $post->getKey(),
        'event'        => 'updated',
        'description'  => 'RAW_DESCRIPTION_SECRET',
        'log_name'     => 'RAW_LOG_SECRET',
        'properties'   => ['old' => ['prefs' => ['Private' => 'NESTED_OLD_SECRET', 'safe' => 'old sibling']],
            'changed'            => ['prefs' => ['Private' => 'NESTED_NEW_SECRET', 'safe' => 'new sibling'], 'hidden_note' => 'MODEL_HIDDEN_SECRET', 'token' => 'MASK_SECRET']],
    ]);
    $this->actingAsRecordViewer();
    Gate::policy(PrivacyFixturePost::class, RecordViewPolicy::class);
    $presenter = app(ActivityDetailPresenter::class);
    $data = $presenter->generalData($record);
    $changes = $presenter->changesData($record);
    $relations = $presenter->relationsData($record);
    expect($data)->not->toHaveKey('activity');
    expect(json_encode([$data, $changes, $relations]))->not->toContain('SECRET')->toContain('old sibling', 'new sibling');
});

it('does not project or search raw legacy descriptions or unknown event and log names', function (): void {
    $post = PrivacyFixturePost::withoutEvents(static fn () => PrivacyFixturePost::query()->create(['name' => 'SUBJECT_SECRET_NAME']));
    $record = Activity::query()->create([
        'subject_type' => $post->getMorphClass(), 'subject_id' => $post->getKey(),
        'event'        => 'RAW_EVENT_SECRET', 'description' => 'RAW_DESCRIPTION_SECRET',
        'log_name'     => 'RAW_LOG_SECRET', 'properties' => ['attributes' => ['name' => 'Safe']],
    ]);
    $this->actingAsRecordViewer();
    Gate::policy(PrivacyFixturePost::class, RecordViewPolicy::class);
    $read = app(ActivityScopeResolver::class)->read($post);
    expect($read->builder()?->first()?->getAttributes())->not->toHaveKey('description')->not->toHaveKey('properties')
        ->and($read->builder()?->first()?->event)->toBeNull()->and($read->builder()?->first()?->log_name)->toBeNull();
    expect($read->stats()['other'])->toBe(1)->and($read->options('event'))->toBe([])->and($read->options('log_name'))->toBe([]);
    DB::enableQueryLog();
    DB::flushQueryLog();

    foreach (['search' => 'RAW_DESCRIPTION_SECRET', 'event' => 'RAW_EVENT_SECRET', 'log_name' => 'RAW_LOG_SECRET'] as $key => $value) {
        expect($read->paginate(ActivityLogFilterData::fromArray([$key => $value]))->total())->toBe(0);
    }
    expect(json_encode(DB::getQueryLog()))->not->toContain('description');
    DB::disableQueryLog();
    expect(DB::table('activity_log')->find($record->id)->description)->toBe('RAW_DESCRIPTION_SECRET');
});

it('restores legacy safe siblings against the fresh locked model without restoring protected fields', function (): void {
    config()->set('moontrail.ui_adapter', 'moonshine');
    $post = PrivacyFixturePost::query()->create(['name' => 'Current', 'token' => 'CURRENT_TOKEN', 'hidden_note' => 'CURRENT_HIDDEN', 'excluded_note' => 'CURRENT_EXCLUDED',
        'prefs'                                         => ['Private' => 'STALE_PRIVATE', 'safe' => 'current sibling', 'nullable' => null, 'current_only' => true]]);
    $version = $post->versions()->firstOrFail();
    $version->update(['snapshot' => ['name' => 'Restored', 'token' => 'LEGACY_SECRET', 'hidden_note' => 'LEGACY_HIDDEN', 'excluded_note' => 'LEGACY_EXCLUDED',
        'prefs'                             => ['Private' => 'LEGACY_NESTED', 'safe' => 'restored sibling', 'nullable' => 'new value']]]);
    Event::listen(ModelRollingBack::class, static function () use ($post): void {
        DB::table('test_posts')->where('id', $post->id)->update(['prefs' => json_encode(['Private' => 'FRESH_PRIVATE', 'safe' => 'current sibling', 'nullable' => null, 'current_only' => true])]);
    });
    $actual = null;
    app(RollbackService::class)->rollback($post, $version->version, ['prefs' => [function ($attribute, $value, $fail) use (&$actual): void {
        $actual = $value;
    }]]);
    $fresh = $post->fresh();
    expect($fresh->name)->toBe('Restored')->and($fresh->token)->toBe('CURRENT_TOKEN')
        ->and($fresh->hidden_note)->toBe('CURRENT_HIDDEN')->and($fresh->excluded_note)->toBe('CURRENT_EXCLUDED')
        ->and($fresh->prefs)->toBe(['Private' => 'FRESH_PRIVATE', 'safe' => 'restored sibling', 'nullable' => 'new value', 'current_only' => true])
        ->and($actual)->toBe($fresh->prefs);
});

it('declines protected-only and legacy marker-only rollback without writing a version', function (): void {
    config()->set('moontrail.ui_adapter', 'moonshine');
    $post = PrivacyFixturePost::query()->create(['name' => 'Present', 'token' => 'PRESENT_TOKEN', 'prefs' => ['Private' => 'PRESENT_PRIVATE']]);
    $version = $post->versions()->firstOrFail();
    $version->update(['snapshot' => ['token' => 'OLD_TOKEN', 'prefs' => ['Private' => 'OLD_PRIVATE'], 'name' => '********']]);
    expect(fn () => app(RollbackService::class)->rollback($post, $version->version))
        ->toThrow(NoChangesToRollbackException::class);
    expect($post->fresh()->name)->toBe('Present')->and($post->versions()->count())->toBe(1);
});

it('preserves missing, null, protected nested and ambiguous list shapes while restoring safe scalar siblings', function (): void {
    config()->set('moontrail.ui_adapter', 'moonshine');
    config()->set('moontrail.ui.hidden_fields', ['prefs.private', 'prefs.missing', 'secret', 'prefs.malformed.private']);
    $post = PrivacyFixturePost::query()->create(['name' => 'Present', 'prefs' => [
        'Private' => null, 'safe' => 'current', 'malformed' => 'CURRENT_OPAQUE', 'list' => [['secret' => 'CURRENT_PRIVATE', 'safe' => 1], ['safe' => 2]],
    ]]);
    $version = $post->versions()->firstOrFail();
    $version->update(['snapshot' => ['name' => 'Restored', 'prefs' => [
        'Private' => 'OLD_PRIVATE', 'missing' => 'OLD_MISSING', 'safe' => 'restored', 'malformed' => ['private' => 'OLD_NESTED', 'safe' => 'OLD_SAFE'],
        'list'    => [['secret' => 'OLD_LIST_SECRET', 'safe' => 3]],
    ]]]);
    app(RollbackService::class)->rollback($post, $version->version);
    expect($post->fresh()->prefs)->toBe(['Private' => null, 'safe' => 'restored', 'malformed' => 'CURRENT_OPAQUE', 'list' => [['secret' => 'CURRENT_PRIVATE', 'safe' => 1], ['safe' => 2]]])
        ->and($post->fresh()->name)->toBe('Restored');
});

it('does not disclose actual validator messages or raw diagnostic exception chains', function (): void {
    config()->set('moontrail.ui_adapter', 'moonshine');
    $post = PrivacyFixturePost::query()->create(['name' => 'Present', 'prefs' => ['Private' => 'CURRENT_PRIVATE', 'safe' => 'current']]);
    $version = $post->versions()->firstOrFail();
    $version->update(['snapshot' => ['name' => 'changed', 'prefs' => ['safe' => 'restored']]]);

    try {
        app(RollbackService::class)->rollback($post, $version->version, ['prefs' => [function ($attribute, $value, $fail): void {
            $fail('VALIDATOR_SECRET:' . $value['Private']);
        }]]);

        throw new LogicException('Expected validation failure');
    } catch (ValidationException $e) {
        expect(json_encode($e->errors()))->not->toContain('VALIDATOR_SECRET', 'CURRENT_PRIVATE')
            ->and($e->getPrevious())->toBeNull();
    }
    expect($post->fresh()->name)->toBe('Present');
    $raw = new RuntimeException('DIAGNOSTIC_SECRET', 15, new RuntimeException('CHAIN_SECRET'));
    expect(json_encode(app(MoonTrailLogger::class)->withException($raw)))->not->toContain('DIAGNOSTIC_SECRET', 'CHAIN_SECRET');
    expect(RollbackConflictClassifier::classify($raw)->getPrevious())->toBeNull();
});

it('sanitizes actual observer delete in both drivers and passes only safe properties to a custom logger', function (bool $native): void {
    $logger = $native ? new DatabaseActivityLogger : new SpatieActivityLogger;
    $spy = new class($logger) implements ActivityLoggerContract
    {
        public array $payloads = [];

        public function __construct(private readonly ActivityLoggerContract $delegate) {}

        public function log(Model $model, string $event, array $data = []): ?int
        {
            $this->payloads[] = [$event, $data];

            return $this->delegate->log($model, $event, $data);
        }
    };
    app()->instance(ActivityLoggerContract::class, $spy);
    $post = PrivacyFixturePost::query()->create(['name' => 'SAFE_OBSERVER_NAME', 'hidden_note' => 'OBSERVER_SECRET', 'prefs' => ['Private' => 'PRIVATE_OBSERVER_SECRET', 'safe' => 'SAFE_SIBLING']]);
    $post->update(['prefs' => ['Private' => 'NEXT_OBSERVER_SECRET', 'safe' => 'NEXT_SAFE_SIBLING']]);
    $post->delete();
    expect(array_column($spy->payloads, 0))->toBe(['created', 'updated', 'deleted']);
    expect(json_encode($spy->payloads))->not->toContain('OBSERVER_SECRET', 'NEXT_OBSERVER_SECRET')->toContain('SAFE_SIBLING', 'NEXT_SAFE_SIBLING');
    $table = $native ? 'moontrail_activity_log' : 'activity_log';
    expect(DB::table($table)->where('subject_type', $post->getMorphClass())->count())->toBe(3);
    expect(json_encode(DB::table($table)->where('subject_type', $post->getMorphClass())->pluck('properties')))->not->toContain('OBSERVER_SECRET', 'NEXT_OBSERVER_SECRET')->toContain('NEXT_SAFE_SIBLING');
})->with([false, true]);

it('renders sanitized legacy MoonShine and Livewire UI and revokes direct access', function (): void {
    $post = PrivacyFixturePost::withoutEvents(static fn () => PrivacyFixturePost::query()->create(['name' => 'PRIVATE_SUBJECT_LABEL_SENTINEL']));
    $record = Activity::query()->create([
        'subject_type' => $post->getMorphClass(), 'subject_id' => $post->getKey(), 'event' => 'updated',
        'description'  => 'RAW_DESCRIPTION_SENTINEL', 'log_name' => 'RAW_LOG_SENTINEL',
        'properties'   => ['old' => ['prefs' => ['Private' => 'OLD_VALUE_SENTINEL', 'safe' => 'old sibling']], 'attributes' => ['prefs' => ['Private' => 'NEW_VALUE_SENTINEL', 'safe' => 'new sibling'], 'hidden_note' => 'HIDDEN_VALUE_SENTINEL', 'token' => 'MASK_VALUE_SENTINEL']],
    ]);
    $this->actingAsRecordViewer();
    Gate::policy(PrivacyFixturePost::class, RecordViewPolicy::class);
    $resource = app(MoonTrailResource::class);
    $resource->setItemID($record->id);
    $wrapped = $resource->findItem();
    expect($wrapped)->not->toBeNull()->and($wrapped->toArray())->not->toHaveKey('properties')
        ->and(json_encode($wrapped->toArray()))->not->toContain('SENTINEL');

    $html = $resource->getDetailFields()->map(static function (object $field) use ($record, $resource): string {
        $field->fillCast($record, $resource->getCaster());
        $content = $field->preview();

        return is_string($content) ? $content : $content->render();
    })->implode('');
    expect($html)->not->toContain('SENTINEL')->toContain('old sibling', 'new sibling');
    $response = $this->withoutMiddleware()->get(route('moonshine.moontrail.diff', ['activity' => $record->id]))->assertOk();
    expect($response->getContent())->not->toContain('SENTINEL')->toContain('old sibling', 'new sibling');
    $actor = app(MoonTrailAuthResolver::class)->resolveUser();
    config()->set('moontrail.ui_adapter', 'livewire');
    $this->actingAs($actor, 'web');
    $diff = Livewire::test(ActivityDiffModal::class)
        ->call('open', $record->id)->assertSee('old sibling')->assertSee('new sibling')->assertDontSee('SENTINEL');
    $detail = Livewire::test(ActivityDetailModal::class)
        ->call('open', $record->id)->assertDontSee('SENTINEL')->call('setTab', 'relations')->assertDontSee('SENTINEL')
        ->call('setTab', 'changes')->assertSee('old sibling')->assertDontSee('SENTINEL');
    Gate::policy(PrivacyFixturePost::class, DenyRollbackPolicy::class);
    $diff->call('open', $record->id)->assertDontSee('old sibling')->assertSee(__('moontrail::ui.no_records_found'));
    $detail->call('setTab', 'general')->assertSee(__('moontrail::ui.no_records_found'));
});

it('omits flattened protected descendants from real native and Spatie storage and emitted payload', function (bool $native): void {
    $post = PrivacyFixturePost::withoutEvents(static fn () => PrivacyFixturePost::query()->create(['name' => 'Safe']));
    $payloads = [];
    Event::listen(ActivityLogged::class, static function (ActivityLogged $event) use (&$payloads): void {
        $payloads[] = $event->payload;
    });
    $logger = $native ? new DatabaseActivityLogger : new SpatieActivityLogger;
    $table = $native ? 'moontrail_activity_log' : 'activity_log';
    $id = $logger->log($post, 'updated', [
        'old'        => ['Prefs.Private.child' => 'FLAT_ANCESTOR_SECRET', 'credentials.ToKeN.value' => 'FLAT_INTERIOR_SECRET', 'name' => 'safe old'],
        'attributes' => ['prefs' => ['private.child' => 'MIXED_ANCESTOR_SECRET', 'safe' => 'safe nested'], 'hidden_note.descendant' => 'MODEL_ANCESTOR_SECRET'],
        'changed'    => ['wrapper.0.secret.child' => 'INDEXED_ANCESTOR_SECRET', 'name' => 'safe new'],
    ]);
    $raw = json_encode([DB::table($table)->find($id)?->properties, $payloads]);
    expect($raw)->not->toContain('FLAT_ANCESTOR_SECRET', 'FLAT_INTERIOR_SECRET', 'MIXED_ANCESTOR_SECRET', 'MODEL_ANCESTOR_SECRET', 'INDEXED_ANCESTOR_SECRET')
        ->toContain('safe old', 'safe nested', 'safe new');
})->with([false, true]);

it('conceals flattened protected descendants in legacy model-aware diffs and locked rollback', function (): void {
    config()->set('moontrail.ui_adapter', 'moonshine');
    $post = PrivacyFixturePost::query()->create(['name' => 'present', 'prefs' => ['private.child' => 'CURRENT_PRIVATE', 'safe' => 'current sibling']]);
    $record = Activity::query()->create([
        'subject_type' => $post->getMorphClass(), 'subject_id' => $post->getKey(), 'event' => 'updated',
        'description'  => 'Legacy fixture', 'log_name' => 'default',
        'properties'   => ['old' => ['prefs' => ['private.child' => 'OLD_FLAT_SECRET', 'safe' => 'old sibling']], 'attributes' => ['prefs' => ['private.child' => 'NEW_FLAT_SECRET', 'safe' => 'new sibling'], 'hidden_note.child' => 'MODEL_FLAT_SECRET']],
    ]);
    $this->actingAsRecordViewer();
    Gate::policy(PrivacyFixturePost::class, RecordViewPolicy::class);
    $changes = app(ActivityDetailPresenter::class)->changesData($record);
    expect(json_encode($changes))->not->toContain('OLD_FLAT_SECRET', 'NEW_FLAT_SECRET', 'MODEL_FLAT_SECRET')->toContain('old sibling', 'new sibling');
    $response = $this->withoutMiddleware()->get(route('moonshine.moontrail.diff', ['activity' => $record->id]))->assertOk();
    expect($response->getContent())->not->toContain('OLD_FLAT_SECRET', 'NEW_FLAT_SECRET', 'MODEL_FLAT_SECRET')->toContain('old sibling', 'new sibling');
    $version = $post->versions()->firstOrFail();
    $version->update(['snapshot' => ['name' => 'restored', 'prefs' => ['private.child' => 'RESTORE_FLAT_SECRET', 'safe' => 'restored sibling']]]);
    app(RollbackService::class)->rollback($post, $version->version);
    expect($post->fresh()->prefs)->toBe(['private.child' => 'CURRENT_PRIVATE', 'safe' => 'restored sibling']);
});
