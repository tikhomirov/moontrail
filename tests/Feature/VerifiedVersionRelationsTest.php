<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use MoonShine\MoonTrail\Versioning\VersionManager;

// Exact plain Eloquent relation shapes used by the public 634bea3 source,
// evaluated against safe current test dependencies and synthetic rows only.
class PriorRelationshipPost extends Model
{
    protected $table = 'test_posts';

    public function getMorphClass(): string
    {
        return TestPost::class;
    }

    /** @return MorphMany<ModelVersion, $this> */
    public function versions(): MorphMany
    {
        return $this->morphMany(ModelVersion::class, 'versionable')->orderByDesc('version');
    }

    /** @return MorphOne<ModelVersion, $this> */
    public function latestVersion(): MorphOne
    {
        return $this->morphOne(ModelVersion::class, 'versionable')->latestOfMany('version');
    }
}

class PriorRelationshipVersion extends Model
{
    protected $table = 'model_versions';

    /** @return MorphTo<Model, $this> */
    public function versionable(): MorphTo
    {
        return $this->morphTo();
    }
}

final class GloballyScopedRelationPost extends TestPost
{
    protected static function booted(): void
    {
        self::addGlobalScope('visible-relation-subject', static fn ($query) => $query->where('name', '!=', 'Hidden'));
    }
}

beforeEach(function (): void {
    config()->set('moontrail.versioning.enabled', false);
});

it('preserves actual prior plain Eloquent eager, count and existence semantics on synthetic verified records', function (): void {
    $one = TestPost::query()->create(['name' => 'One']);
    $two = TestPost::query()->create(['name' => 'Two']);
    $manager = app(VersionManager::class);
    $first = $manager->createVersion($one, 'created');
    $manager->createVersion($one, 'updated');
    $manager->createVersion($two, 'created');
    $prior = PriorRelationshipPost::query()->with(['versions', 'latestVersion'])->withCount('versions')->findOrFail($one->getKey());
    expect($prior->versions->pluck('version')->all())->toBe([2, 1])
        ->and($prior->latestVersion->version)->toBe(2)
        ->and($prior->versions_count)->toBe(2)
        ->and(PriorRelationshipPost::query()->whereHas('versions')->count())->toBe(2);
    expect(PriorRelationshipVersion::query()->with('versionable')->findOrFail($first->id)->versionable->getKey())->toBe($one->getKey());
});

it('eager loads exact verified versions and latest for distinct concrete parents', function (): void {
    $one = TestPost::query()->create(['name' => 'One']);
    $two = TestPost::query()->create(['name' => 'Two']);
    $manager = app(VersionManager::class);
    $manager->createVersion($one, 'created');
    $manager->createVersion($one, 'updated');
    $manager->createVersion($two, 'created');
    expect($one->versions()->pluck('version')->all())->toBe([2, 1])
        ->and($one->latestVersion()->first()?->version)->toBe(2)
        ->and((new TestPost)->versions()->count())->toBe(0);
    $posts = TestPost::query()->with(['versions', 'latestVersion'])->orderBy('id')->get();
    expect($posts[0]->versions->pluck('version')->all())->toBe([2, 1])
        ->and($posts[0]->latestVersion?->version)->toBe(2)
        ->and($posts[1]->versions->pluck('version')->all())->toBe([1])
        ->and($posts[1]->latestVersion?->version)->toBe(1);
});

it('does not silently report zero or empty when constructing an unsupported SQL aggregate or existence relationship', function (): void {
    $post = TestPost::query()->create(['name' => 'Example']);
    app(VersionManager::class)->createVersion($post, 'created');
    // A verified row exists; until correlated verification can be proven, fail
    // explicitly rather than publishing a plausible false zero.
    expect(fn () => TestPost::query()->withCount('versions')->get())->toThrow(BadMethodCallException::class)
        ->and(fn () => TestPost::query()->whereHas('versions')->get())->toThrow(BadMethodCallException::class);
});

it('eager resolves a persisted version reference rather than a blank prototype', function (): void {
    $post = TestPost::query()->create(['name' => 'Example']);
    $version = app(VersionManager::class)->createVersion($post, 'created');
    expect($version->versionable()->first()?->getKey())->toBe($post->getKey());
    $loaded = ModelVersion::query()->with('versionable')->findOrFail($version->id);
    expect($loaded->versionable?->getKey())->toBe($post->getKey());
});

it('selects latest before any external filter and never falls back to an older version', function (): void {
    $post = TestPost::query()->create(['name' => 'Example']);
    $manager = app(VersionManager::class);
    $manager->createVersion($post, 'created');
    $manager->createVersion($post, 'updated');
    expect($post->latestVersion()->get()->pluck('version')->all())->toBe([2])
        ->and($post->latestVersion()->where('event', 'created')->first())->toBeNull();
    $loaded = TestPost::query()->with(['latestVersion' => static fn ($query) => $query->where('event', 'created')])->findOrFail($post->getKey());
    expect($loaded->latestVersion)->toBeNull();
    $filtered = TestPost::query()->with(['versions' => static fn ($query) => $query->where('event', 'created')])->findOrFail($post->getKey());
    expect($filtered->versions->pluck('version')->all())->toBe([1]);
    expect(TestPost::query()->with('versions.versionable')->findOrFail($post->getKey())->versions->first()->versionable->getKey())->toBe($post->getKey());
});

it('rejects projected-away proof, unsafe widening and manually keyed unsaved direct models', function (): void {
    $post = TestPost::query()->create(['name' => 'Example']);
    app(VersionManager::class)->createVersion($post, 'created');
    $unsaved = new TestPost;
    $unsaved->forceFill(['id' => $post->getKey()]);
    expect($unsaved->versions()->count())->toBe(0)->and($unsaved->latestVersion()->first())->toBeNull();
    expect(fn () => TestPost::query()->select('id')->with('versions')->get())->toThrow(RuntimeException::class, 'fully hydrated')
        ->and(fn () => $post->versions()->orWhere('id', 1)->get())->toThrow(BadMethodCallException::class)
        ->and(fn () => $post->versions()->select('id')->get())->toThrow(BadMethodCallException::class)
        ->and(fn () => $post->latestVersion()->first(['id']))->toThrow(BadMethodCallException::class)
        ->and(fn () => $post->latestVersion()->firstOrFail(['id']))->toThrow(BadMethodCallException::class)
        ->and(fn () => $post->versions()->find(1, ['id']))->toThrow(BadMethodCallException::class)
        ->and(fn () => $post->versions()->findOrFail(1, ['id']))->toThrow(BadMethodCallException::class)
        ->and(fn () => $post->latestVersion()->sole(['id']))->toThrow(BadMethodCallException::class)
        ->and(fn () => $post->versions()->paginate(10, ['id']))->toThrow(BadMethodCallException::class)
        ->and(fn () => TestPost::query()->with(['versions' => static fn ($query) => $query->select('id')])->get())->toThrow(BadMethodCallException::class)
        ->and(fn () => TestPost::query()->with(['versions' => static fn ($query) => $query->orWhere('id', 1)])->get())->toThrow(BadMethodCallException::class);
});

it('retains the host soft-delete scope when resolving a verified inverse subject', function (): void {
    $post = TestPost::query()->create(['name' => 'Example']);
    $version = app(VersionManager::class)->createVersion($post, 'created');
    $post->delete();
    expect($version->versionable()->first())->toBeNull()
        ->and(ModelVersion::query()->with('versionable')->findOrFail($version->id)->versionable)->toBeNull();
});

it('does not rebind an inverse eager version with missing or forged proof', function (): void {
    $post = TestPost::query()->create(['name' => 'Example']);
    $version = app(VersionManager::class)->createVersion($post, 'created');
    expect(fn () => ModelVersion::query()->select('id', 'versionable_type', 'versionable_id')->with('versionable')->findOrFail($version->id))->toThrow(RuntimeException::class);
    $version->forceFill(['identity_generation' => (string) Str::uuid()])->save();
    expect(fn () => ModelVersion::query()->with('versionable')->findOrFail($version->id))->toThrow(RuntimeException::class);
});

it('structurally confines alternate boolean-or predicates for direct, absent, unsaved and eager relationships', function (): void {
    $one = TestPost::query()->create(['name' => 'One']);
    $two = TestPost::query()->create(['name' => 'Two']);
    $empty = TestPost::query()->create(['name' => 'No versions']);
    $manager = app(VersionManager::class);
    $first = $manager->createVersion($one, 'created');
    $second = $manager->createVersion($two, 'created');
    expect($one->versions()->where('event', '=', 'created', 'or')->pluck('id')->all())->toBe([$first->id])
        ->and($one->versions()->whereIn('id', [$second->id], 'or')->pluck('id')->all())->toBe([])
        ->and($one->versions()->whereRaw('1 = 1', [], 'or')->pluck('id')->all())->toBe([$first->id])
        ->and($empty->versions()->whereRaw('1 = 1', [], 'or')->count())->toBe(0);
    $unsaved = new TestPost;
    $unsaved->forceFill(['id' => $two->getKey()]);
    expect($unsaved->versions()->where('event', '=', 'created', 'or')->count())->toBe(0)
        ->and($unsaved->latestVersion()->whereRaw('1 = 1', [], 'or')->first())->toBeNull();
    $parents = TestPost::query()->whereKey([$one->getKey(), $empty->getKey()])->with([
        'versions' => static fn ($query) => $query->whereRaw('1 = 1', [], 'or'),
    ])->orderBy('id')->get();
    expect($parents[0]->versions->pluck('id')->all())->toBe([$first->id])
        ->and($parents[1]->versions->count())->toBe(0);
    $onlyEmpty = TestPost::query()->with(['versions' => static fn ($query) => $query->whereRaw('1 = 1', [], 'or')])->findOrFail($empty->getKey());
    expect($onlyEmpty->versions->count())->toBe(0)
        ->and((new ModelVersion)->versionable()->whereRaw('1 = 1', [], 'or')->first())->toBeNull();
});

it('rejects dirty persisted subject keys even when incarnation timestamps match', function (): void {
    $one = TestPost::query()->create(['name' => 'One']);
    $two = TestPost::query()->create(['name' => 'Two']);
    $two->forceFill(['created_at' => $one->getRawOriginal('created_at')])->save();
    $manager = app(VersionManager::class);
    $manager->createVersion($one, 'created');
    $manager->createVersion($two, 'created');
    $one->forceFill(['id' => $two->getKey()]);
    expect(fn () => $one->versions()->first())->toThrow(RuntimeException::class, 'fully hydrated')
        ->and(fn () => $one->newCollection([$one])->load('versions'))->toThrow(RuntimeException::class, 'fully hydrated');
});

it('does not silently ignore inverse scope-changing or unknown constraints', function (): void {
    $post = TestPost::query()->create(['name' => 'Example']);
    $version = app(VersionManager::class)->createVersion($post, 'created');
    expect(fn () => $version->versionable()->withTrashed())->toThrow(BadMethodCallException::class)
        ->and(fn () => $version->versionable()->onlyTrashed())->toThrow(BadMethodCallException::class)
        ->and(fn () => $version->versionable()->nonexistentScope())->toThrow(BadMethodCallException::class)
        ->and(fn () => $version->versionable()->constrain([TestPost::class => static fn ($query) => $query->where('name', 'missing')]))->toThrow(BadMethodCallException::class);
    $filtered = ModelVersion::query()->with(['versionable' => static fn ($query) => $query->where('name', 'missing')])->findOrFail($version->id);
    expect($filtered->versionable)->toBeNull();
});

it('preserves ordinary non-soft-delete global host scopes and morph-specific eager constraints', function (): void {
    $visible = GloballyScopedRelationPost::query()->create(['name' => 'Visible']);
    $hidden = GloballyScopedRelationPost::query()->create(['name' => 'Hidden']);
    $manager = app(VersionManager::class);
    $first = $manager->createVersion($visible, 'created');
    $second = $manager->createVersion($hidden, 'created');
    expect($first->versionable()->first()?->getKey())->toBe($visible->getKey())
        ->and($second->versionable()->first())->toBeNull();
    $versions = ModelVersion::query()->whereKey([$first->id, $second->id])->with([
        'versionable' => static fn ($query) => $query
            ->constrain([GloballyScopedRelationPost::class => static fn ($candidate) => $candidate->where('name', 'Visible')])
            ->morphWith([GloballyScopedRelationPost::class => ['versions']]),
    ])->orderBy('id')->get();
    expect($versions[0]->versionable?->getKey())->toBe($visible->getKey())
        ->and($versions[0]->versionable->versions->pluck('version')->all())->toBe([1])
        ->and($versions[1]->versionable)->toBeNull();
});

it('fails explicitly above the concrete eager relationship batch limit', function (): void {
    $manager = app(VersionManager::class);
    for ($i = 0; $i < 41; $i++) {
        $post = TestPost::query()->create(['name' => 'Bounded ' . $i]);
        $manager->createVersion($post, 'created');
    }
    expect(fn () => TestPost::query()->with('versions')->get())->toThrow(RuntimeException::class, 'batch limit')
        ->and(fn () => ModelVersion::query()->with('versionable')->get())->toThrow(RuntimeException::class, 'batch limit');
});

it('rejects polymorphic correlated inverse existence before ordinary morph join construction', function (): void {
    $post = TestPost::query()->create(['name' => 'Example']);
    app(VersionManager::class)->createVersion($post, 'created');
    expect(fn () => ModelVersion::query()->whereHas('versionable')->get())->toThrow(BadMethodCallException::class, 'Correlated version subject')
        ->and(fn () => ModelVersion::query()->whereHasMorph('versionable', [TestPost::class])->get())->toThrow(BadMethodCallException::class, 'Correlated version subject')
        ->and(fn () => ModelVersion::query()->whereHasMorph('versionable', '*')->get())->toThrow(BadMethodCallException::class, 'Correlated version subject')
        ->and(fn () => ModelVersion::query()->withCount('versionable')->get())->toThrow(BadMethodCallException::class, 'Correlated version subject');
});

it('supports verified direct history windows but rejects ambiguous eager windows', function (): void {
    $post = TestPost::query()->create(['name' => 'Example']);
    $manager = app(VersionManager::class);
    $manager->createVersion($post, 'created');
    $manager->createVersion($post, 'updated');
    expect($post->versions()->limit(1)->get()->pluck('version')->all())->toBe([2])
        ->and($post->versions()->take(1)->get()->pluck('version')->all())->toBe([2])
        ->and($post->versions()->skip(1)->take(1)->get()->pluck('version')->all())->toBe([1])
        ->and(fn () => TestPost::query()->with(['versions' => static fn ($query) => $query->limit(1)])->get())->toThrow(BadMethodCallException::class, 'eager query composition');
});
