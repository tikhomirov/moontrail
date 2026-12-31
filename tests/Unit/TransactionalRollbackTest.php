<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use MoonShine\MoonTrail\Events\ActivityLogged;
use MoonShine\MoonTrail\Events\ModelRolledBack;
use MoonShine\MoonTrail\Events\ModelRollingBack;
use MoonShine\MoonTrail\Events\VersionCreated;
use MoonShine\MoonTrail\Exceptions\RollbackCancelledException;
use MoonShine\MoonTrail\Logging\DatabaseActivityLogger;
use MoonShine\MoonTrail\Logging\SpatieActivityLogger;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\MoonTrailObserver;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use MoonShine\MoonTrail\Versioning\RollbackService;
use Spatie\Activitylog\Models\Activity;

it('rejects missing and empty required validation rules', function (): void {
    config(['moontrail.rollback.require_rules' => true]);
    $post = TestPost::query()->create(['name' => 'Original']);
    $post->update(['name' => 'Current']);

    foreach ([null, []] as $rules) {
        expect(fn () => app(RollbackService::class)->rollback($post, 1, $rules))->toThrow(ValidationException::class);
    }
    expect($post->fresh()->name)->toBe('Current');
});

it('rolls back writes by a veto listener inside the locked transaction', function (): void {
    $post = TestPost::query()->create(['name' => 'Original']);
    $post->update(['name' => 'Current']);
    Event::listen(ModelRollingBack::class, function () use ($post): bool {
        DB::table('test_posts')->where('id', $post->id)->update(['name' => 'Veto mutation']);

        return false;
    });
    expect(fn () => app(RollbackService::class)->rollback($post, 1))->toThrow(RollbackCancelledException::class);
    expect($post->fresh()->name)->toBe('Current');
});

it('does not deliver version or rollback events on outer transaction rollback', function (): void {
    $post = TestPost::query()->create(['name' => 'Original']);
    $post->update(['name' => 'Current']);
    Event::fake([VersionCreated::class, ModelRolledBack::class]);
    DB::beginTransaction();
    app(RollbackService::class)->rollback($post, 1);
    Event::assertNotDispatched(VersionCreated::class);
    Event::assertNotDispatched(ModelRolledBack::class);
    DB::rollBack();
    Event::assertNotDispatched(VersionCreated::class);
    Event::assertNotDispatched(ModelRolledBack::class);
    expect($post->fresh()->name)->toBe('Current');
});

it('honors a restore veto without saving or creating a version', function (): void {
    $post = TestPost::query()->create(['name' => 'Original']);
    $post->update(['name' => 'Current']);
    $post->delete();
    $before = $post->currentVersionNumber();
    TestPost::restoring(static fn (): bool => false);
    expect(fn () => app(RollbackService::class)->rollback($post, 1))->toThrow(RollbackCancelledException::class);
    expect($post->fresh()->trashed())->toBeTrue()->and($post->currentVersionNumber())->toBe($before);
});

it('dispatches committed notifications after observer resumes and isolates listener failure from success', function (): void {
    $post = TestPost::query()->create(['name' => 'Original']);
    $post->update(['name' => 'Current']);
    $seen = [];
    Event::listen(VersionCreated::class, function (VersionCreated $event) use (&$seen): never {
        $seen[] = [$event->version->is_rollback, MoonTrailObserver::isSuspended()];

        throw new RuntimeException('synthetic notification failure');
    });
    Event::listen(ModelRolledBack::class, function () use (&$seen): void {
        $seen[] = 'committed';
    });
    app(RollbackService::class)->rollback($post, 1);
    expect($seen)->toBe([[true, false], 'committed'])->and($post->fresh()->name)->toBe('Original');
});

it('defers native and owned Spatie activity notifications until the outer transaction commits', function (string $driver): void {
    $post = TestPost::query()->create(['name' => 'Original']);
    $logger = $driver === 'database' ? new DatabaseActivityLogger : new SpatieActivityLogger;
    Event::fake([ActivityLogged::class]);
    DB::beginTransaction();
    $logger->log($post, 'updated', ['attributes' => ['name' => 'New']]);
    Event::assertNotDispatched(ActivityLogged::class);
    DB::rollBack();
    Event::assertNotDispatched(ActivityLogged::class);
    DB::beginTransaction();
    $logger->log($post, 'updated', ['attributes' => ['name' => 'New']]);
    Event::assertNotDispatched(ActivityLogged::class);
    DB::commit();
    Event::assertDispatchedTimes(ActivityLogged::class, 1);
})->with(['database', 'spatie']);

it('honors a veto after a prior non-null listener response', function (): void {
    $post = TestPost::query()->create(['name' => 'Original']);
    $post->update(['name' => 'Current']);
    Event::listen(ModelRollingBack::class, static fn (): bool => true);
    Event::listen(ModelRollingBack::class, static fn (): bool => false);
    expect(fn () => app(RollbackService::class)->rollback($post, 1))->toThrow(RollbackCancelledException::class);
    expect($post->fresh()->name)->toBe('Current');
});

it('does not report failed activity persistence as a committed ActivityLogged event', function (string $driver): void {
    $post = TestPost::query()->create(['name' => 'Original']);
    $logger = $driver === 'database' ? new DatabaseActivityLogger : new SpatieActivityLogger;

    if ($driver === 'database') {
        MoonTrailActivity::creating(static fn (): bool => false);
    } else {
        Activity::creating(static fn (): bool => false);
    }
    Event::fake([ActivityLogged::class]);
    expect($logger->log($post, 'updated', ['attributes' => ['name' => 'New']]))->toBeNull();
    Event::assertNotDispatched(ActivityLogged::class);
})->with(['database', 'spatie']);
