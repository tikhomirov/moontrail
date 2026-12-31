<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use MoonShine\MoonTrail\Exceptions\VersionLimitExceededException;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\MoonTrailObserver;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use MoonShine\MoonTrail\Versioning\VersionManager;
use MoonShine\MoonTrail\Versioning\VersionStore;

beforeEach(function (): void {
    config()->set('moontrail.versioning.enabled', false);
});

it('never reuses a sequence after max one retention and deleting all retained versions', function (): void {
    config()->set('moontrail.versioning.max_versions', 1);
    $post = TestPost::query()->create(['name' => 'First']);
    $manager = app(VersionManager::class);
    expect($manager->createVersion($post, 'created')->version)->toBe(1)
        ->and($manager->createVersion($post, 'updated')->version)->toBe(2)
        ->and($manager->createVersion($post, 'updated')->version)->toBe(3);
    $post->versions()->delete();
    expect($manager->createVersion($post, 'updated')->version)->toBe(4);
});

it('does not delete retained history on compatibility preflight', function (): void {
    config()->set('moontrail.versioning.max_versions', 1);
    $post = TestPost::query()->create(['name' => 'First']);
    $manager = app(VersionManager::class);
    $manager->createVersion($post, 'created');
    $manager->enforceLimit($post);
    expect($post->versions()->count())->toBe(1);
});

it('takes the persisted subject snapshot instead of stale dirty direct model attributes', function (): void {
    $post = TestPost::query()->create(['name' => 'Persisted']);
    $post->name = 'Unpersisted';
    $manager = app(VersionManager::class);
    expect($manager->createVersion($post, 'updated')->snapshot['name'])->toBe('Persisted');
});

it('upgrades the actual installed legacy migration and seeds surviving maximum while quarantining unattested identities', function (): void {
    $post = MoonTrailObserver::withoutTracking(static fn (): TestPost => TestPost::query()->create(['name' => 'current']));
    Schema::drop('moontrail_activity_claims');
    Schema::drop('moontrail_activity_codec_attestations');
    Schema::drop('moontrail_identity_upgrades');
    Schema::drop('moontrail_version_ledger');
    Schema::drop('moontrail_version_store');
    Schema::drop('model_versions');
    (require __DIR__ . '/../../database/migrations/2024_01_01_000001_create_model_versions_table.php')->up();

    foreach ([1, 3] as $n) {
        DB::table('model_versions')->insert([
            'versionable_type' => $post->getMorphClass(), 'versionable_id' => $post->getKey(), 'version' => $n, 'snapshot' => json_encode(['name' => 'legacy ' . $n]), 'event' => 'created',
        ]);
    }
    DB::table('model_versions')->insert([
        'versionable_type' => 'UnknownLegacyAlias', 'versionable_id' => 900, 'version' => 7, 'snapshot' => json_encode(['name' => 'quarantined']), 'event' => 'created',
    ]);
    config()->set('moontrail.versioning.legacy_subjects', [TestPost::class => ['class' => TestPost::class, 'table' => 'test_posts']]);
    $migration = require __DIR__ . '/../../database/migrations/2026_12_31_000005_create_version_ledger.php';
    $migration->up();
    (require __DIR__ . '/../../database/migrations/2026_12_31_000007_add_activity_provenance.php')->up();
    (require __DIR__ . '/../../database/migrations/2026_12_31_000008_widen_version_identity_keys.php')->up();
    (require __DIR__ . '/../../database/migrations/2026_12_31_000009_widen_native_activity_identity_keys.php')->up();
    (require __DIR__ . '/../../database/migrations/2026_12_31_000010_prepare_native_activity_provenance.php')->up();
    (require __DIR__ . '/../../database/migrations/2026_12_31_000011_preserve_spent_activity_claims.php')->up();
    expect($post->versions()->pluck('version')->all())->toBe([3, 1])
        ->and(app(VersionManager::class)->createVersion($post, 'updated')->version)->toBe(4)
        ->and((bool) DB::table('moontrail_version_ledger')->where('subject_type', 'UnknownLegacyAlias')->value('retired'))->toBeTrue();
    expect(DB::table('model_versions')->where('versionable_type', 'UnknownLegacyAlias')->count())->toBe(1);
});

it('preserves sequence and retained rows after prevent, append cancellation and overflow', function (): void {
    $post = TestPost::query()->create(['name' => 'first']);
    $manager = app(VersionManager::class);
    $first = $manager->createVersion($post, 'created');
    config()->set('moontrail.versioning.max_versions', 1);
    config()->set('moontrail.versioning.overflow_strategy', 'prevent');
    expect(fn () => $manager->createVersion($post, 'updated'))->toThrow(VersionLimitExceededException::class);
    expect($post->versions()->pluck('version')->all())->toBe([1]);
    config()->set('moontrail.versioning.overflow_strategy', 'delete_oldest');
    Event::listen('eloquent.creating: ' . ModelVersion::class, static fn (): false => false);
    expect(fn () => $manager->createVersion($post, 'updated'))->toThrow(RuntimeException::class);
    expect($post->versions()->pluck('version')->all())->toBe([1]);
    expect((int) DB::table('moontrail_version_ledger')->value('high_water'))->toBe(1);
    DB::table('moontrail_version_ledger')->update(['high_water' => VersionStore::MAX_VERSION]);
    expect(fn () => $manager->createVersion($post, 'updated'))->toThrow(RuntimeException::class);
    expect($post->versions()->pluck('version')->all())->toBe([1]);
});

it('rejects a reused key when the persisted incarnation anchor changes and refuses origin mismatch', function (): void {
    $post = TestPost::query()->create(['name' => 'first']);
    $manager = app(VersionManager::class);
    $manager->createVersion($post, 'created');
    DB::table('test_posts')->where('id', $post->id)->update(['created_at' => '1999-01-01 01:00:00']);
    $fresh = $post->fresh();
    expect(fn () => $manager->createVersion($fresh, 'updated'))->toThrow(RuntimeException::class);
    expect(fn () => $manager->getVersion($fresh, 1))->toThrow(RuntimeException::class);
    DB::table('moontrail_version_store')->update(['origin_digest' => str_repeat('f', 64)]);
    expect(fn () => $manager->createVersion($fresh, 'updated'))->toThrow(RuntimeException::class);
    expect(ModelVersion::query()->count())->toBe(1);
});

it('retires the durable ledger on an actual hard-delete event and refuses attaching history to a recreated key', function (): void {
    config()->set('moontrail.versioning.enabled', true);
    $post = TestPost::query()->create(['name' => 'old identity']);
    $id = $post->getKey();
    $post->forceDelete();
    $ledger = DB::table('moontrail_version_ledger')->first();
    expect((bool) $ledger->retired)->toBeTrue();
    DB::table('test_posts')->insert(['id' => $id, 'name' => 'new identity']);
    $fresh = TestPost::query()->findOrFail($id);
    expect(fn () => app(VersionManager::class)->createVersion($fresh, 'created'))->toThrow(RuntimeException::class);
    expect(fn () => app(VersionManager::class)->getVersion($fresh, 1))->toThrow(RuntimeException::class);
});

it('rejects mixed-subject diff and unverified raw version relationship while preserving positive reference', function (): void {
    $one = TestPost::query()->create(['name' => 'One']);
    $two = TestPost::query()->create(['name' => 'Two']);
    $manager = app(VersionManager::class);
    $first = $manager->createVersion($one, 'created');
    $second = $manager->createVersion($two, 'created');
    expect($first->versionable()->first()?->getKey())->toBe($one->getKey());
    expect(fn () => $manager->diff($first, $second))->toThrow(RuntimeException::class);
    expect(fn () => $manager->diffWithCurrent($first, $two))->toThrow(RuntimeException::class);
});

it('rotates a verified frozen backup epoch and rejects an older manifest without mutating the store', function (): void {
    $post = TestPost::query()->create(['name' => 'current']);
    $manager = app(VersionManager::class);
    $manager->createVersion($post, 'created');
    $store = new VersionStore;
    $connection = $post->getConnection();
    $old = $store->restoreManifest($connection);
    $manager->createVersion($post, 'updated');
    $latest = $store->restoreManifest($connection);
    expect(fn (): string => $store->rotateRestoredEpoch($connection, $old))->toThrow(RuntimeException::class);
    expect($store->restoreManifest($connection))->toBe($latest);
    $epoch = $store->rotateRestoredEpoch($connection, $latest);
    expect($epoch)->not->toBe($latest['epoch'])->and($store->restoreManifest($connection)['store_uuid'])->toBe($latest['store_uuid'])
        ->and($manager->createVersion($post, 'updated')->version)->toBe(3);
});

it('quarantines ambiguous legacy aliases and refuses duplicate sequence migration without deleting rows', function (): void {
    $db = DB::connection();
    $schema = $db->getSchemaBuilder();
    $schema->drop('moontrail_version_ledger');
    $schema->drop('moontrail_version_store');
    $schema->drop('model_versions');
    (require __DIR__ . '/../../database/migrations/2024_01_01_000001_create_model_versions_table.php')->up();

    foreach (['aliasA', 'aliasB'] as $type) {
        $db->table('model_versions')->insert(['versionable_type' => $type, 'versionable_id' => 10, 'version' => 1, 'snapshot' => '{}', 'event' => 'created']);
    }
    config()->set('moontrail.versioning.legacy_subjects', [
        'aliasA' => ['class' => TestPost::class, 'table' => 'test_posts'],
        'aliasB' => ['class' => TestPost::class, 'table' => 'test_posts'],
    ]);
    $migration = require __DIR__ . '/../../database/migrations/2026_12_31_000005_create_version_ledger.php';
    $migration->up();
    (require __DIR__ . '/../../database/migrations/2026_12_31_000007_add_activity_provenance.php')->up();
    expect($db->table('moontrail_version_ledger')->where('retired', true)->count())->toBe(2)
        ->and($db->table('model_versions')->count())->toBe(2);
    // Simulate an interrupted/manual legacy table with duplicate canonical sequences and null digest.
    $db->table('model_versions')->insert(['versionable_type' => 'aliasA', 'versionable_id' => 10, 'version' => 1, 'snapshot' => '{}', 'event' => 'created']);
    expect(fn () => $migration->up())->toThrow(RuntimeException::class);
    expect((bool) $db->table('moontrail_version_store')->value('ready'))->toBeFalse()
        ->and($db->table('model_versions')->count())->toBe(3);
});

final class LedgerPrivacyPost extends TestPost
{
    protected $hidden = ['body'];

    protected function versionExcludedFields(): array
    {
        return ['email'];
    }
}

it('applies concrete model hidden and version excludes to legacy version comparison', function (): void {
    $post = new LedgerPrivacyPost;
    $post->fill(['name' => 'current', 'body' => 'protected', 'email' => 'excluded']);
    $post->save();
    $manager = app(VersionManager::class);
    $first = $manager->createVersion($post, 'created');
    $second = $manager->createVersion($post, 'updated');
    $first->update(['snapshot' => ['name' => 'before', 'body' => 'LEGACY_PRIVATE_BEFORE', 'email' => 'LEGACY_EXCLUDED_BEFORE']]);
    $second->update(['snapshot' => ['name' => 'after', 'body' => 'LEGACY_PRIVATE_AFTER', 'email' => 'LEGACY_EXCLUDED_AFTER']]);
    expect(json_encode($manager->diff($first, $second)))->not->toContain('LEGACY_PRIVATE', 'LEGACY_EXCLUDED')->toContain('before', 'after');
});

it('rejects stale caller incarnation before creating first ledger for replacement subject', function (): void {
    $post = TestPost::query()->create(['name' => 'old']);
    $id = $post->getKey();
    DB::table('test_posts')->where('id', $id)->delete();
    DB::table('test_posts')->insert(['id' => $id, 'name' => 'replacement', 'created_at' => '1999-01-01 01:00:00']);
    expect(fn () => app(VersionManager::class)->createVersion($post, 'updated'))->toThrow(RuntimeException::class);
    expect(DB::table('moontrail_version_ledger')->count())->toBe(0);
});

it('denies a captured model history after current authorized subject incarnation changes', function (): void {
    $post = TestPost::query()->create(['name' => 'old']);
    $manager = app(VersionManager::class);
    $first = $manager->createVersion($post, 'created');
    $this->actingAsRecordViewer();
    expect(app(RecordAuthorizationResolver::class)->versions($post)->count())->toBe(1);
    DB::table('test_posts')->where('id', $post->getKey())->update(['created_at' => '1999-01-01 01:00:00']);
    expect(fn () => app(RecordAuthorizationResolver::class)->versions($post)->count())
        ->toThrow(AuthorizationException::class);
    expect(fn () => $manager->getVersion($post, $first->version))->toThrow(RuntimeException::class);
});
