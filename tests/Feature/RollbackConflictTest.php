<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\MoonTrail\Contracts\RollbackStrategyContract;
use MoonShine\MoonTrail\Events\ModelRollingBack;
use MoonShine\MoonTrail\Tests\Fixtures\AllowRollbackPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\TestAdmin;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;

function rollbackConflictFixture(): array
{
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    $post = TestPost::query()->create(['name' => 'Original', 'body' => 'Body']);
    $post->update(['name' => 'Changed']);
    $admin = TestAdmin::query()->create(['name' => 'Admin', 'email' => 'rollback-errors@example.test']);
    test()->actingAs($admin, MoonShineAuth::getGuardName())->withoutMiddleware()->withSession([]);

    return [$post, $post->versions()->where('version', 1)->firstOrFail()];
}

it('returns 409 and conflict toast when actual persisted state changes after preview', function (): void {
    [$post, $target] = rollbackConflictFixture();
    $confirmation = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $target->id])->assertOk()->json('confirmation');
    DB::table('test_posts')->where('id', $post->id)->update(['name' => 'Concurrent edit']);
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $confirmation])
        ->assertStatus(409)->assertSessionHas('toast.message', __('moontrail::ui.rollback_error_conflict'));
    expect($post->fresh()->name)->toBe('Concurrent edit');
});

it('returns 422 and cancellation toast on actual synchronous veto of a confirmed rollback', function (): void {
    [$post, $target] = rollbackConflictFixture();
    $confirmation = $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $target->id])->assertOk()->json('confirmation');
    Event::listen(ModelRollingBack::class, static fn (): bool => false);
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => $confirmation])
        ->assertStatus(422)->assertSessionHas('toast.message', __('moontrail::ui.rollback_error_cancelled'));
    expect($post->fresh()->name)->toBe('Changed');
});

it('keeps the legacy three-parameter raw strategy callable but fails closed for unsupported UI', function (): void {
    [$post, $target] = rollbackConflictFixture();
    $strategy = new class implements RollbackStrategyContract
    {
        public int $calls = 0;

        public function rollback(Model $model, int $targetVersion, ?array $rules = null): Model
        {
            $this->calls++;

            return $model;
        }
    };
    app()->instance(RollbackStrategyContract::class, $strategy);
    $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $target->id])->assertStatus(409);
    $this->post(route('moonshine.moontrail.rollback'), ['modelVersion' => $target->id, 'confirmation' => 'invalid'])->assertStatus(409);
    expect($strategy->calls)->toBe(0)->and(app(RollbackStrategyContract::class)->rollback($post, 1, []))->toBe($post)->and($strategy->calls)->toBe(1);
});
