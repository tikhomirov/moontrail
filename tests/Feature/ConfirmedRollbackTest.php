<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityTimeline;
use MoonShine\MoonTrail\Contracts\ConfirmedRollbackContract;
use MoonShine\MoonTrail\Contracts\RollbackContextProvider;
use MoonShine\MoonTrail\Contracts\RollbackRulesProvider;
use MoonShine\MoonTrail\Events\ModelRollingBack;
use MoonShine\MoonTrail\Exceptions\RollbackConflictException;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Tests\Fixtures\AllowedRollbackPost;
use MoonShine\MoonTrail\Tests\Fixtures\AllowRollbackPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\DenyRollbackPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\RecordViewPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\TestAdmin;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;

it('rejects direct user rollback without an explicit confirmation', function (): void {
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    $post = TestPost::query()->create(['name' => 'Original']);
    $post->update(['name' => 'Current']);
    $admin = TestAdmin::query()->create(['name' => 'Admin', 'email' => 'confirm@example.test']);
    $this->actingAs($admin, MoonShineAuth::getGuardName())->withoutMiddleware();
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $post->versions()->where('version', 1)->firstOrFail()->id])->assertStatus(409);
    expect($post->fresh()->name)->toBe('Current');
});

function confirmedRollbackFixture(): array
{
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    $post = TestPost::query()->create(['name' => 'Original', 'password' => 'private-original']);
    $post->update(['name' => 'Current', 'password' => 'private-current']);
    $admin = TestAdmin::query()->create(['name' => 'Admin', 'email' => 'confirm@example.test']);
    test()->actingAs($admin, MoonShineAuth::getGuardName())->withoutMiddleware()->withSession([]);

    return [$post, $post->versions()->where('version', 1)->firstOrFail(), $admin];
}

it('issues an opaque HTTP confirmation and accepts only one successful use', function (): void {
    [$post, $target] = confirmedRollbackFixture();
    $token = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $target->id])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('confirmation');
    expect($token)->toBeString()->not->toContain('private-current')->not->toContain('Original');
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token . 'tampered'])->assertStatus(409);
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token])->assertRedirect();
    expect($post->fresh()->name)->toBe('Original')->and($post->fresh()->password)->toBe('private-current');
    $last = $post->currentVersionNumber();
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token])->assertStatus(409);
    expect($post->currentVersionNumber())->toBe($last)->and(DB::table('moontrail_rollback_consumptions')->count())->toBe(1);
});

it('rejects same-tick untracked protected updates, changed actor, epoch and target', function (string $change): void {
    [$post, $target] = confirmedRollbackFixture();
    $token = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $target->id])->assertOk()->json('confirmation');
    match ($change) {
        'private' => DB::table('test_posts')->where('id', $post->id)->update(['password' => 'untracked-private']),
        'actor'   => $this->actingAs(TestAdmin::query()->create(['name' => 'Other', 'email' => 'other@example.test']), MoonShineAuth::getGuardName()),
        'epoch'   => DB::table('moontrail_version_store')->where('id', 1)->update(['epoch' => 'new-test-epoch']),
        'target'  => DB::table('model_versions')->where('id', $target->id)->update(['snapshot' => json_encode(['name' => 'Changed target'])]),
        'key'     => config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]),
        'session' => app('session')->driver()->migrate(),
    };
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token])->assertStatus(409);
    expect($post->fresh()->name)->toBe('Current')->and(DB::table('moontrail_rollback_consumptions')->count())->toBe(0);
})->with(['private', 'actor', 'epoch', 'target', 'key', 'session']);

it('denies a previously confirmed target after rollback authorization revocation', function (): void {
    [$post, $target] = confirmedRollbackFixture();
    $token = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $target->id])->assertOk()->json('confirmation');
    Gate::policy(TestPost::class, DenyRollbackPolicy::class);
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token])->assertNotFound();
    expect($post->fresh()->name)->toBe('Current');
});

it('rejects expired or wrong version confirmations and pruned targets', function (): void {
    [$post, $target] = confirmedRollbackFixture();
    $token = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $target->id])->assertOk()->json('confirmation');
    $other = $post->versions()->where('version', 2)->firstOrFail();
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $other->id, 'confirmation' => $token])->assertStatus(409);
    $this->travel(6)->minutes();
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token])->assertStatus(409);
    $this->travelBack();
    $token = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $target->id])->assertOk()->json('confirmation');
    $target->delete();
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token])->assertNotFound();
    expect($post->fresh()->name)->toBe('Current');
});

it('rechecks trusted tenant context and requires current server validation rules', function (): void {
    [$post, $target] = confirmedRollbackFixture();
    $context = new class implements RollbackContextProvider
    {
        public string $tenant = 'tenant-a';

        public function context(Model $actor, Model $subject): string
        {
            return $this->tenant;
        }
    };
    app()->instance(RollbackContextProvider::class, $context);
    $token = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $target->id])->assertOk()->json('confirmation');
    $context->tenant = 'tenant-b';
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token])->assertStatus(409);
    $context->tenant = 'tenant-a';
    config(['moontrail.rollback.require_rules' => true]);
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token, 'rules' => ['name' => 'string']])->assertStatus(422);
    $rules = new class implements RollbackRulesProvider
    {
        public array $value = [];

        public function rules(Model $subject): array
        {
            return $this->value;
        }
    };
    app()->instance(RollbackRulesProvider::class, $rules);
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token])->assertStatus(422);
    $rules->value = ['name' => 'min:100'];
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token])->assertStatus(422);
    expect($post->fresh()->name)->toBe('Current')->and(DB::table('moontrail_rollback_consumptions')->count())->toBe(0);
    $rules->value = ['name' => 'required|string'];
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token])->assertRedirect();
    expect($post->fresh()->name)->toBe('Original');
});

it('denies a source write by a trusted pre-event listener on confirmed rollback and rolls it back', function (): void {
    [$post, $target] = confirmedRollbackFixture();
    $token = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $target->id])->assertOk()->json('confirmation');
    Event::listen(ModelRollingBack::class, function () use ($post): void {
        DB::table('test_posts')->where('id', $post->id)->update(['password' => 'listener-change']);
    });
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token])->assertStatus(409);
    expect($post->fresh()->name)->toBe('Current')->and($post->fresh()->password)->toBe('private-current')->and(DB::table('moontrail_rollback_consumptions')->count())->toBe(0);
});

it('rolls back the source, sequence and receipt on failed version persistence', function (): void {
    [$post, $target] = confirmedRollbackFixture();
    $token = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $target->id])->assertOk()->json('confirmation');
    $before = $post->currentVersionNumber();
    ModelVersion::creating(static fn (): bool => false);
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token])->assertStatus(409);
    expect($post->fresh()->name)->toBe('Current')->and($post->currentVersionNumber())->toBe($before)->and(DB::table('moontrail_rollback_consumptions')->count())->toBe(0)
        ->and((int) DB::table('moontrail_version_ledger')->where('identity_digest', $target->getRawOriginal('identity_digest'))->value('high_water'))->toBe($before);
});

it('uses the same confirmation in Livewire and forbids direct execution without preview', function (): void {
    [$post, $target, $actor] = confirmedRollbackFixture();
    config(['moontrail.ui_adapter' => 'livewire']);
    $this->actingAs($actor, 'web');
    $timeline = Livewire::test(ActivityTimeline::class, ['model' => $post]);
    $timeline->call('selectVersion', $target->id)->call('rollback')->assertForbidden();
    $timeline = Livewire::test(ActivityTimeline::class, ['model' => $post]);
    $timeline->call('selectVersion', $target->id)->call('promptRollback')->assertSet('confirmingRollback', true)->call('rollback')->assertSet('confirmingRollback', false)->assertSet('confirmation', null);
    expect($post->fresh()->name)->toBe('Original');
});

it('requires explicit authenticated headless context and invalidates a changed context or guard', function (): void {
    [$post, $target, $actor] = confirmedRollbackFixture();
    config(['moontrail.ui_adapter' => 'headless', 'moontrail.auth_guard' => 'web']);
    $this->actingAs($actor, 'web');
    $service = app(ConfirmedRollbackContract::class);
    expect(fn () => $service->issue($target->id, $post))->toThrow(AuthorizationException::class);
    $token = $service->issue($target->id, $post, 'trusted-client-a');
    expect(fn () => $service->confirm($target->id, $token, $post, 'trusted-client-b'))->toThrow(RollbackConflictException::class);
    config(['moontrail.auth_guard' => MoonShineAuth::getGuardName()]);
    expect(fn () => $service->confirm($target->id, $token, $post, 'trusted-client-a'))->toThrow(RollbackConflictException::class);
    config(['moontrail.auth_guard' => 'web']);
    $service->confirm($target->id, $token, $post, 'trusted-client-a');
    expect($post->fresh()->name)->toBe('Original');
});

it('does not bypass an explicit Gate denial with a legacy MoonShine model opt-in', function (): void {
    $post = AllowedRollbackPost::query()->create(['name' => 'Original']);
    $post->update(['name' => 'Current']);
    Gate::policy($post::class, RecordViewPolicy::class);
    Gate::before(static fn ($actor, $ability): ?false => $ability === 'rollback' ? false : null);
    $actor = TestAdmin::query()->create(['name' => 'Admin', 'email' => 'explicit-deny@example.test']);
    $this->actingAs($actor, MoonShineAuth::getGuardName())->withoutMiddleware();
    $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $post->versions()->where('version', 1)->firstOrFail()->id])->assertNotFound();
    expect($post->fresh()->name)->toBe('Current');
});

it('does not issue a web confirmation when no server session has been started', function (): void {
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    $post = TestPost::query()->create(['name' => 'Original']);
    $post->update(['name' => 'Current']);
    $admin = TestAdmin::query()->create(['name' => 'Admin', 'email' => 'no-session@example.test']);
    $this->actingAs($admin, MoonShineAuth::getGuardName())->withoutMiddleware();
    $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $post->versions()->where('version', 1)->firstOrFail()->id])->assertNotFound();
    expect($post->fresh()->name)->toBe('Current');
});

it('reauthorizes under the subject lock after a trusted veto listener revokes rollback permission', function (): void {
    [$post, $target] = confirmedRollbackFixture();
    $token = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $target->id])->assertOk()->json('confirmation');
    Event::listen(ModelRollingBack::class, static function (): void {
        Gate::policy(TestPost::class, DenyRollbackPolicy::class);
    });
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token])->assertNotFound();
    expect($post->fresh()->name)->toBe('Current')->and(DB::table('moontrail_rollback_consumptions')->count())->toBe(0);
});

it('rechecks the actual locked state after trusted validation callbacks before consuming confirmation', function (): void {
    [$post, $target] = confirmedRollbackFixture();
    $provider = new class($post->id) implements RollbackRulesProvider
    {
        public function __construct(private readonly int $id) {}

        public function rules(Model $subject): array
        {
            return ['name' => [function (): void {
                DB::table('test_posts')->where('id', $this->id)->update(['password' => 'validator-side-effect']);
            }]];
        }
    };
    app()->instance(RollbackRulesProvider::class, $provider);
    $token = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $target->id])->assertOk()->json('confirmation');
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $token])->assertStatus(409);
    expect($post->fresh()->name)->toBe('Current')->and($post->fresh()->password)->toBe('private-current')->and(DB::table('moontrail_rollback_consumptions')->count())->toBe(0);
});
