<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use MoonShine\MoonTrail\Traits\HasMoonTrailVersioning;
use MoonShine\MoonTrail\Versioning\VersionIdentity;
use MoonShine\MoonTrail\Versioning\VersionManager;
use MoonShine\MoonTrail\Versioning\VersionStore;

final class UnanchoredRetiredPost extends Model
{
    use HasMoonTrailVersioning;

    public $timestamps = false;

    protected $table = 'unanchored_retired_posts';

    protected $fillable = ['name'];
}

it('prunes aged payloads of verified hard-deleted subjects without changing durable ledger and spent receipts', function (): void {
    config()->set('moontrail.versioning.enabled', true);
    $old = TestPost::query()->create(['name' => 'Retired example']);
    $old->forceDelete();
    $fresh = TestPost::query()->create(['name' => 'Fresh retired']);
    $fresh->forceDelete();
    $id = (string) $old->getKey();
    $oldVersions = ModelVersion::query()->where('versionable_id', $id);
    $count = $oldVersions->count();
    expect($count)->toBeGreaterThan(0);
    $oldVersions->update(['created_at' => now()->subDays(100)]);
    // Wrong-generation payload is not owned by the retired tuple.
    $wrong = $oldVersions->firstOrFail()->replicate(['id', 'activity_provenance', 'activity_correlation']);
    $wrong->setAttribute('identity_generation', (string) Str::uuid());
    $wrong->setAttribute('version', 100);
    $wrong->save();
    $store = new VersionStore;
    $before = $store->restoreManifest(DB::connection());
    $freshCount = ModelVersion::query()->where('versionable_id', (string) $fresh->getKey())->count();
    expect($store->pruneBefore(now()->subDays(90), TestPost::class))->toBe($count)
        ->and(ModelVersion::query()->whereKey($wrong->getKey())->exists())->toBeTrue()
        ->and(ModelVersion::query()->where('versionable_id', (string) $fresh->getKey())->count())->toBe($freshCount)
        ->and($store->restoreManifest(DB::connection()))->toBe($before)
        ->and($store->pruneBefore(now()->subDays(90)))->toBe(0);
    DB::table('test_posts')->insert(['id' => $old->getKey(), 'name' => 'Recreated']);
    $recreated = TestPost::query()->findOrFail($old->getKey());
    expect(fn () => app(VersionManager::class)->createVersion($recreated, 'created'))->toThrow(RuntimeException::class);
});

it('prunes known unanchored retirement without current model and keeps unknown and competing legacy quarantine', function (): void {
    Schema::create('unanchored_retired_posts', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    $subject = UnanchoredRetiredPost::query()->create(['name' => 'Unanchored']);
    $subject->delete();
    $store = new VersionStore;
    $ledger = DB::table('moontrail_version_ledger')->where('subject_class', UnanchoredRetiredPost::class)->first();
    expect($ledger)->not->toBeNull()->and($ledger->subject_anchor)->toBeNull()->and((bool) $ledger->retired)->toBeTrue();
    $knownCount = ModelVersion::query()->where('identity_digest', $ledger->identity_digest)->count();
    $unknown = (array) $ledger;
    $unknown['subject_key'] = '90001';
    $unknown['subject_type'] = 'UnknownLegacyAlias';
    $unknown['subject_class'] = null;
    $unknown['subject_table'] = null;
    $unknown['generation'] = (string) Str::uuid();
    $unknown['identity_digest'] = VersionIdentity::digest($store->uuid(DB::connection()), $unknown['subject_type'], $unknown['subject_key']);
    DB::table('moontrail_version_ledger')->insert($unknown);
    $ambiguous = (array) $ledger;
    $ambiguous['subject_key'] = '90002';
    $ambiguous['subject_type'] = 'OldAliasOne';
    $ambiguous['generation'] = (string) Str::uuid();
    $ambiguous['identity_digest'] = VersionIdentity::digest($store->uuid(DB::connection()), $ambiguous['subject_type'], $ambiguous['subject_key']);
    DB::table('moontrail_version_ledger')->insert($ambiguous);
    $competing = $ambiguous;
    $competing['subject_type'] = 'OldAliasTwo';
    $competing['generation'] = (string) Str::uuid();
    $competing['identity_digest'] = VersionIdentity::digest($store->uuid(DB::connection()), $competing['subject_type'], $competing['subject_key']);
    DB::table('moontrail_version_ledger')->insert($competing);

    foreach ([$unknown, $ambiguous, $competing] as $entry) {
        ModelVersion::query()->create(['versionable_type' => $entry['subject_type'], 'versionable_id' => $entry['subject_key'], 'version' => 1, 'snapshot' => ['name' => 'Quarantined'], 'event' => 'created'])
            ->forceFill(['identity_digest' => $entry['identity_digest'], 'identity_generation' => $entry['generation']])->save();
    }
    ModelVersion::query()->update(['created_at' => now()->subDays(100)]);
    $before = $store->restoreManifest(DB::connection());
    expect($store->pruneBefore(now()->subDays(90)))->toBe($knownCount)
        ->and(ModelVersion::query()->count())->toBe(3)
        ->and($store->restoreManifest(DB::connection()))->toBe($before);
});
