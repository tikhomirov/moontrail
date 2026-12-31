<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Relations;

use BadMethodCallException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Versioning\VersionIdentity;
use MoonShine\MoonTrail\Versioning\VersionStore;
use RuntimeException;

/** @extends MorphTo<Model,ModelVersion> */
final class VerifiedVersionSubject extends MorphTo
{
    /** @var list<ModelVersion> */
    private array $versions = [];

    /** @var array<int,Model|null> */
    private array $matched = [];

    /** @var list<array{string,array<array-key,mixed>}> */
    private array $filters = [];

    private bool $eager = false;

    private mixed $verifiedFrom = null;

    /** @param array<array-key,mixed> $parameters */
    public function __call($method, $parameters): mixed
    {
        if (! in_array($method, ['where', 'whereRaw', 'whereIn', 'whereNotIn', 'whereNull', 'whereNotNull', 'whereBetween', 'whereDate', 'orderBy', 'orderByDesc', 'with'], true)) {
            throw new BadMethodCallException('Unsupported verified version subject query composition.');
        }

        if ($this->eager) {
            $this->filters[] = [$method, $parameters];

            return $this;
        }

        // Do not use MorphTo::__call: its macro buffer swallows unknown
        // methods, which would silently discard a requested constraint.
        self::applyFilter($this->query, $method, $parameters);

        return $this;
    }

    public static function forVersion(ModelVersion $version): self
    {
        if (! $version->exists) {
            /** @var Builder<Model> $query */
            $query = VersionRelationScope::empty();
            $relation = new self($query, $version, 'versionable_id', 'id', 'versionable_type', 'versionable');
            $relation->verifiedFrom = $query->getQuery()->from;

            return $relation;
        }
        $subject = (new VersionStore)->referenceSubject($version);

        return new self(self::scopedQuery($subject), $version, 'versionable_id', $subject->getKeyName(), 'versionable_type', 'versionable');
    }

    public function addConstraints(): void
    {
        // Construction already created the proof-constrained source, or empty
        // prototype. Never add a standalone bare morph foreign-key query.
    }

    /** @param array<array-key,ModelVersion> $models */
    public function addEagerConstraints(array $models): void
    {
        if (count($models) > VersionRelationScope::MAX_EAGER_PARENTS) {
            throw new RuntimeException('Version subject eager load exceeds the verified parent batch limit.');
        }
        $this->versions = array_values($models);
        $this->eager = true;
    }

    /** @return Collection<int,ModelVersion> */
    public function getEager(): Collection
    {
        if (! $this->eager || $this->query->getQuery()->from !== $this->verifiedFrom || $this->query->getQuery()->wheres
            || $this->query->getQuery()->columns !== null || $this->query->getQuery()->joins || $this->query->getQuery()->unions
            || $this->morphableEagerLoadCounts !== []) {
            throw new BadMethodCallException('Unsupported verified version subject query composition.');
        }

        foreach ($this->versions as $version) {
            $subject = (new VersionStore)->referenceSubject($version);
            $query = self::scopedQuery($subject);
            $from = $query->getQuery()->from;
            $query->with($this->query->getEagerLoads());

            if (isset($this->morphableEagerLoads[$subject::class])) {
                $query->with($this->morphableEagerLoads[$subject::class]);
            }

            foreach ($this->filters as [$method, $parameters]) {
                self::applyFilter($query, $method, $parameters);
            }

            if (isset($this->morphableConstraints[$subject::class])) {
                ($this->morphableConstraints[$subject::class])($query);
            }
            $raw = $query->getQuery();

            if ($raw->from !== $from || $raw->joins || $raw->unions || $raw->groups || $raw->havings
                || ($raw->columns !== null && $raw->columns !== ['*'] && $raw->columns !== [$subject->getTable() . '.*'])) {
                throw new BadMethodCallException('Unsupported verified version subject query composition.');
            }
            $actual = self::verifyResult($version, $query->first());
            $this->matched[spl_object_id($version)] = $actual;

        }

        return new Collection($this->versions);
    }

    /** @param array<array-key,ModelVersion> $models @param Collection<int,Model> $results @return array<array-key,ModelVersion> */
    public function match(array $models, Collection $results, $relation): array
    {
        foreach ($models as $model) {
            $model->setRelation($relation, $this->matched[spl_object_id($model)] ?? null);
        }

        return $models;
    }

    /** @param array<string> $columns */
    public function first($columns = ['*']): ?Model
    {
        return self::verifyResult($this->child, $this->query->first($columns));
    }

    public function getResults(): ?Model
    {
        return $this->first();
    }

    /** @param array<string> $columns @return Collection<int,Model> */
    public function get($columns = ['*']): Collection
    {
        $subject = $this->first($columns);

        return new Collection($subject instanceof Model ? [$subject] : []);
    }

    // Eloquent hasMorph/whereHasMorph bypass getRelationExistenceQuery
    // and synthesize ordinary belongsTo joins from these metadata getters.
    // No such unverified morph query is part of the guarded relationship API.
    public function getMorphType(): never
    {
        throw new BadMethodCallException('Correlated version subject query composition is unsupported.');
    }

    public function getForeignKeyName(): never
    {
        throw new BadMethodCallException('Correlated version subject query composition is unsupported.');
    }

    /** @param Builder<Model> $query @param Builder<ModelVersion> $parentQuery */
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*']): never
    {
        throw new BadMethodCallException('Correlated version subject query composition is unsupported.');
    }

    public function withTrashed(): never
    {
        throw new BadMethodCallException('Version subject relation preserves host default scopes.');
    }

    public function withoutTrashed(): never
    {
        throw new BadMethodCallException('Version subject relation preserves host default scopes.');
    }

    public function onlyTrashed(): never
    {
        throw new BadMethodCallException('Version subject relation preserves host default scopes.');
    }

    /** @param array<mixed> $with */
    public function morphWith(array $with): self
    {
        if (! $this->eager) {
            throw new BadMethodCallException('Morph-specific eager definitions require concrete eager loading.');
        }

        return parent::morphWith($with);
    }

    /** @param array<mixed> $withCount */
    public function morphWithCount(array $withCount): never
    {
        throw new BadMethodCallException('Morph-specific correlated counts are unsupported.');
    }

    /** @param array<mixed> $callbacks */
    public function constrain(array $callbacks): self
    {
        if (! $this->eager) {
            throw new BadMethodCallException('Morph-specific constraints require concrete eager loading.');
        }

        return parent::constrain($callbacks);
    }

    /**
     * @param Builder<Model> $query
     * @param array<array-key,mixed> $parameters
     */
    private static function applyFilter(Builder $query, string $method, array $parameters): void
    {
        $filter = [$query, $method];

        if (! is_callable($filter)) {
            throw new BadMethodCallException('Unsupported verified version subject query composition.');
        }
        $filter(...$parameters);
    }

    /** @return Builder<Model> */
    private static function scopedQuery(Model $subject): Builder
    {
        // The unscoped identity proof is not the result: the host's default
        // scopes (including SoftDeletes) must apply to the actual query.
        $scoped = $subject->newQuery()->withoutEagerLoads()->whereKey($subject->getKey())->useWritePdo();

        return $subject->newQueryWithoutScopes()->fromSub($scoped->toBase(), $subject->getTable())->useWritePdo();
    }

    private static function verifyResult(ModelVersion $version, ?Model $actual): ?Model
    {
        if (! $actual instanceof Model) {
            return null;
        }
        $expected = (new VersionStore)->referenceSubject($version);
        VersionRelationScope::assertHydrated($actual);

        if ($actual->getConnection() !== $expected->getConnection()
            || VersionIdentity::for($actual) != VersionIdentity::for($expected)) {
            throw new RuntimeException('Version reference is unavailable.');
        }

        return $actual;
    }
}
