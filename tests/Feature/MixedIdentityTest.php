<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Support\ActivityLogFilterData;
use MoonShine\MoonTrail\Support\ActivityScopeResolver;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;
use MoonShine\MoonTrail\Traits\HasMoonTrail;
use Spatie\Activitylog\Models\Activity;

final class MixedIdentitySubject extends Model
{
    use HasMoonTrail;

    public $incrementing = false;

    protected $table = 'mixed_identity_subjects';

    protected $keyType = 'string';

    protected $fillable = ['id', 'name'];
}

final class MixedIdentityActor extends Authenticatable
{
    public $incrementing = false;

    protected $table = 'mixed_identity_actors';

    protected $keyType = 'string';

    protected $fillable = ['id', 'name'];
}

final class MixedIdentityPolicy
{
    public function view(MixedIdentityActor $actor, MixedIdentitySubject $subject): bool
    {
        return $actor->exists && $subject->exists;
    }

    public function rollback(MixedIdentityActor $actor, MixedIdentitySubject $subject): bool
    {
        return $this->view($actor, $subject);
    }
}

function mixedIdentityFixture(string $driver): MixedIdentityActor
{
    config(['moontrail.activity_logger' => $driver, 'moontrail.rollback.validation' => 'none']);
    restartMoonTrailRuntimeFixture();
    Schema::create('mixed_identity_subjects', static function (Blueprint $table): void {
        $table->string('id', 64)->primary();
        $table->string('name');
        $table->timestamps();
    });
    Schema::create('mixed_identity_actors', static function (Blueprint $table): void {
        $table->string('id', 64)->primary();
        $table->string('name');
        $table->timestamps();
    });

    if ($driver === 'spatie') {
        // Host-owned external schema, explicitly prepared by the test owner.
        Schema::table('activity_log', static function (Blueprint $table): void {
            $table->string('subject_id', 64)->nullable()->change();
            $table->string('causer_id', 64)->nullable()->change();
        });
    }
    $actor = MixedIdentityActor::query()->create(['id' => (string) Str::uuid(), 'name' => 'Actor']);
    test()->actingAs($actor, MoonShineAuth::getGuardName());
    test()->withoutMiddleware()->withSession([]);
    Gate::policy(MixedIdentitySubject::class, MixedIdentityPolicy::class);

    return $actor;
}

it('preserves actual decimal UUID and ULID subjects plus UUID author and causer in confirmed UI rollback', function (string $driver): void {
    $actor = mixedIdentityFixture($driver);
    $class = $driver === 'database' ? MoonTrailActivity::class : Activity::class;

    foreach (['45', (string) Str::uuid(), (string) Str::ulid()] as $key) {
        $subject = MixedIdentitySubject::query()->create(['id' => $key, 'name' => 'before']);
        $subject->update(['name' => 'after']);
        $version = $subject->versions()->where('version', 1)->firstOrFail();
        $activity = $class::query()->findOrFail($version->activity_id);
        expect((string) $version->versionable_id)->toBe($key)
            ->and($version->author_id)->toBe($actor->id)
            ->and((string) $activity->getRawOriginal('subject_id'))->toBe($key)
            ->and($activity->getRawOriginal('causer_id'))->toBe($actor->id)
            ->and($version->activity)->toBeInstanceOf($class);
        $this->get(route('moonshine.moontrail.version.diff', ['version' => $version->id]))->assertOk();
        $token = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $version->id])->assertOk()->json('confirmation');
        $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $version->id, 'confirmation' => $token])->assertRedirect()->assertSessionHas('toast.message', __('moontrail::ui.rollback_success'));
        expect($subject->fresh()->name)->toBe('before')->and($subject->versions()->count())->toBe(3);
        $read = app(ActivityScopeResolver::class)->read($subject);
        expect($read->builder(new ActivityLogFilterData(search: $key))?->count())->toBe(2);
    }
})->with(['database', 'spatie']);

it('denies noncanonical stored and requested identity forms even with a permissive policy', function (): void {
    mixedIdentityFixture('database');
    $resolver = app(RecordAuthorizationResolver::class);
    $key = '550e8400-e29b-41d4-a716-446655440000';
    MixedIdentitySubject::query()->create(['id' => $key, 'name' => 'valid']);

    foreach (['01', mb_strtoupper($key), ' ' . $key] as $invalid) {
        DB::table('mixed_identity_subjects')->insert(['id' => $invalid, 'name' => 'invalid stored value']);
        expect(fn () => $resolver->subject(MixedIdentitySubject::class, $invalid))->toThrow(AuthorizationException::class);
    }
    expect($resolver->subject(MixedIdentitySubject::class, $key)->getKey())->toBe($key);
});
