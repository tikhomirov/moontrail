<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Models;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use MoonShine\MoonTrail\Relations\VerifiedVersionActivity;
use MoonShine\MoonTrail\Relations\VerifiedVersionSubject;
use MoonShine\MoonTrail\Support\ActivityRuntime;
use MoonShine\MoonTrail\Versioning\VersionStore;

/**
 * @property int $id
 * @property string $versionable_type
 * @property int|string $versionable_id
 * @property int $version
 * @property array<string, mixed> $snapshot
 * @property int|null $activity_id
 * @property string|null $author_type
 * @property int|string|null $author_id
 * @property string $event
 * @property bool $is_rollback
 * @property int|null $rollback_to_version
 *
 * @method static Builder<self> query()
 */
final class ModelVersion extends Model
{
    protected $table = 'model_versions';

    protected $hidden = ['activity_provenance', 'activity_correlation'];

    protected $fillable = [
        'versionable_type',
        'versionable_id',
        'version',
        'snapshot',
        'activity_id',
        'author_type',
        'author_id',
        'event',
        'is_rollback',
        'rollback_to_version',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'snapshot'            => 'array',
        'activity_provenance' => 'array',
        'activity_id'         => 'integer',
        'is_rollback'         => 'boolean',
        'version'             => 'integer',
        'rollback_to_version' => 'integer',
    ];

    /**
     * @var (Closure(): class-string<Model>)|null
     */
    private static ?Closure $activityModelResolver = null;

    /**
     * @param Closure(): class-string<Model> $resolver
     */
    public static function resolveActivityModelUsing(Closure $resolver): void
    {
        self::$activityModelResolver = $resolver;
    }

    /** @return MorphTo<Model, ModelVersion> */
    public function versionable(): MorphTo
    {
        return VerifiedVersionSubject::forVersion($this);
    }

    /** @return MorphTo<Model, $this> */
    public function author(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<Model, ModelVersion> */
    public function activity(): BelongsTo
    {
        /** @var class-string<Model> $activityModel */
        $activityModel = self::$activityModelResolver instanceof Closure
            ? (self::$activityModelResolver)()
            : ActivityRuntime::current()->activityModel;

        // Keep the low-level query empty even if trusted code accesses its builder directly.
        $prototype = new $activityModel;

        return new VerifiedVersionActivity($prototype->newQuery()->whereRaw('1 = 0'), $this, 'activity_id', $prototype->getKeyName(), 'activity');
    }

    /**
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeForModel(Builder $query, Model $model): Builder
    {
        return (new VersionStore)->scope($query, $model);
    }
}
