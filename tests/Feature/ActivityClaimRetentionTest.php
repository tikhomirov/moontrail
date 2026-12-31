<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Provenance\ActivityWriteResult;
use MoonShine\MoonTrail\Tests\Fixtures\AllowRollbackPolicy;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use MoonShine\MoonTrail\Versioning\VersionManager;
use MoonShine\MoonTrail\Versioning\VersionStore;
use Spatie\Activitylog\Models\Activity;

it('never releases a spent claim when both original version and activity are pruned and raw bytes are restored', function (string $driver): void {
    config(['moontrail.activity_logger' => $driver]);
    restartMoonTrailRuntimeFixture();
    $class = $driver === 'database' ? MoonTrailActivity::class : Activity::class;
    $this->travelTo(now()->subDays(10));
    $post = TestPost::query()->create(['name' => 'synthetic original']);
    $version = $post->versions()->firstOrFail();
    $activity = $class::query()->findOrFail($version->activity_id);
    $raw = $activity->getRawOriginal();
    $result = ActivityWriteResult::recorded($version->activity_id, $version->getAttribute('activity_provenance'));
    $version->delete();
    $this->travelBack();
    $this->artisan('moontrail:prune', ['--activity-only' => true, '--days' => 1])->assertExitCode(0);
    expect($class::query()->find($activity->id))->toBeNull()->and($post->versions()->count())->toBe(0);
    // Actual old row restored by a raw archived import without its original claim.
    $raw['moontrail_version_binding'] = null;
    DB::table($activity->getTable())->insert($raw);
    $manager = app(VersionManager::class);
    expect(fn () => $manager->recordObservedVersion($post, 'created', $result))->toThrow(RuntimeException::class)
        ->and($post->versions()->count())->toBe(0);
    $new = $manager->createVersion($post, 'updated');
    expect($new->version)->toBe(2);
})->with(['database', 'spatie']);

it('retired activity cannot revive the authorized link even with original claim, and latest backup manifest detects retirement', function (string $driver): void {
    config(['moontrail.activity_logger' => $driver]);
    restartMoonTrailRuntimeFixture();
    $class = $driver === 'database' ? MoonTrailActivity::class : Activity::class;
    $this->actingAsRecordViewer();
    Gate::policy(TestPost::class, AllowRollbackPolicy::class);
    $this->withoutMiddleware()->withSession([]);
    $this->travelTo(now()->subDays(10));
    $post = TestPost::query()->create(['name' => 'historical synthetic source']);
    $version = $post->versions()->firstOrFail();
    $raw = $class::query()->findOrFail($version->activity_id)->getRawOriginal();
    $this->travelBack();
    $this->get(route('moonshine.moontrail.version.diff', ['version' => $version->id]))->assertOk();
    $store = new VersionStore;
    $before = $store->restoreManifest(DB::connection());
    $this->artisan('moontrail:prune', ['--activity-only' => true, '--days' => 1])->assertExitCode(0);
    $after = $store->restoreManifest(DB::connection());
    expect($after['ledgers'])->toBe($before['ledgers'])
        ->and($after['activity_claims'])->not->toBe($before['activity_claims'])
        ->and(fn (): string => $store->rotateRestoredEpoch(DB::connection(), $before))->toThrow(RuntimeException::class);
    DB::table((new $class)->getTable())->insert($raw);
    expect($version->fresh()->activity)->toBeNull();
    $this->get(route('moonshine.moontrail.version.diff', ['version' => $version->id]))->assertNotFound();
    $this->postJson(route('moonshine.moontrail.rollback.preview'), ['modelVersion' => $version->id])->assertNotFound();
})->with(['database', 'spatie']);

it('burns surviving exact historic V1 claim evidence when its activity was already missing or altered at upgrade', function (string $driver, string $loss): void {
    config(['moontrail.activity_logger' => $driver]);
    restartMoonTrailRuntimeFixture();
    $class = $driver === 'database' ? MoonTrailActivity::class : Activity::class;
    // Coherent pre-C1c metadata fixture. No data has been tracked yet.
    Schema::drop('moontrail_activity_claims');
    Schema::drop('moontrail_activity_codec_attestations');
    Schema::drop('moontrail_identity_upgrades');
    Schema::table('moontrail_version_store', static function (Blueprint $table): void {
        $table->dropColumn('activity_claims_ready');
    });
    $post = TestPost::query()->create(['name' => 'historical source']);
    $version = $post->versions()->firstOrFail();
    $metadata = $version->getAttribute('activity_provenance');
    $activity = $class::query()->findOrFail($version->activity_id);
    $raw = $activity->getRawOriginal();
    expect($metadata['status'])->toBe('recorded')->and($version->activity)->toBeInstanceOf($class);

    if ($loss === 'missing') {
        $activity->delete();
    } else {
        DB::table($activity->getTable())->where('id', $activity->id)->update(['description' => 'changed raw historical row']);
    }
    (require __DIR__ . '/../../database/migrations/2026_12_31_000008_widen_version_identity_keys.php')->up();
    (require __DIR__ . '/../../database/migrations/2026_12_31_000009_widen_native_activity_identity_keys.php')->up();
    (require __DIR__ . '/../../database/migrations/2026_12_31_000011_preserve_spent_activity_claims.php')->up();
    $receipt = DB::table('moontrail_activity_claims')->where('correlation', $metadata['correlation'])->first();
    expect($receipt)->not->toBeNull()->and((bool) $receipt->retired)->toBeTrue()
        ->and($receipt->binding)->toBe($metadata['binding'])
        ->and($version->fresh()->getAttribute('activity_provenance'))->toBe($metadata)
        ->and($version->fresh()->activity)->toBeNull();
    $store = new VersionStore;
    $before = $store->restoreManifest(DB::connection());
    $version->delete();

    if ($loss === 'altered') {
        DB::table($activity->getTable())->where('id', $activity->id)->delete();
    }
    $raw['moontrail_version_binding'] = null;
    DB::table($activity->getTable())->insert($raw);
    expect(fn () => app(VersionManager::class)->recordObservedVersion($post, 'created', ActivityWriteResult::recorded($activity->id, $metadata)))->toThrow(RuntimeException::class)
        ->and($store->restoreManifest(DB::connection())['activity_claims'])->toBe($before['activity_claims']);
})->with(['database', 'spatie'])->with(['missing', 'altered']);

it('denies conflicting historic claim identities and does not infer a receipt from an invalid recorded binding', function (string $driver, string $failure): void {
    config(['moontrail.activity_logger' => $driver]);
    restartMoonTrailRuntimeFixture();
    $class = $driver === 'database' ? MoonTrailActivity::class : Activity::class;
    Schema::drop('moontrail_activity_claims');
    Schema::drop('moontrail_activity_codec_attestations');
    Schema::drop('moontrail_identity_upgrades');
    Schema::table('moontrail_version_store', static function (Blueprint $table): void {
        $table->dropColumn('activity_claims_ready');
    });
    $post = TestPost::query()->create(['name' => 'historical source']);
    $version = $post->versions()->firstOrFail();
    $metadata = $version->getAttribute('activity_provenance');
    $activity = $class::query()->findOrFail($version->activity_id);

    if ($failure === 'conflict') {
        DB::table($activity->getTable())->where('id', $activity->id)->update(['moontrail_version_binding' => str_repeat('f', 64)]);
    } else {
        $activity->delete();
        $metadata['binding'] = str_repeat('f', 64);
        $version->forceFill(['activity_provenance' => $metadata])->save();
    }
    (require __DIR__ . '/../../database/migrations/2026_12_31_000008_widen_version_identity_keys.php')->up();
    (require __DIR__ . '/../../database/migrations/2026_12_31_000009_widen_native_activity_identity_keys.php')->up();
    $migration = require __DIR__ . '/../../database/migrations/2026_12_31_000011_preserve_spent_activity_claims.php';

    if ($failure === 'conflict') {
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Conflicting spent activity receipt; maintenance required.')
            ->and((bool) DB::table('moontrail_version_store')->value('activity_claims_ready'))->toBeFalse()
            ->and(fn (): string => (new VersionStore)->uuid(DB::connection()))->toThrow(RuntimeException::class);
    } else {
        $migration->up();
        expect(DB::table('moontrail_activity_claims')->where('correlation', $metadata['correlation'])->exists())->toBeFalse()
            ->and($version->fresh()->activity)->toBeNull();
    }
})->with(['database', 'spatie'])->with(['conflict', 'invalid']);
