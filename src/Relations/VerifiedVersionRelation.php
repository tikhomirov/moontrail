<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Relations;

use BadMethodCallException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Versioning\VersionStore;
use RuntimeException;

/**
 * Shared implementation; arbitrary correlated SQL cannot prove a PHP incarnation anchor.
 *
 * @template TParent of Model
 */
trait VerifiedVersionRelation
{
    /** @var array<int,array{string,string,string,string}> */
    private array $verifiedParents = [];

    private bool $eager = false;

    private mixed $verifiedFrom = null;

    /** @param array<array-key,mixed> $parameters */
    public function __call($method, $parameters): mixed
    {
        // Preserve the established trusted concrete unfiltered delete helper
        // without attempting DELETE against a derived table. The ledger and
        // activity claims are not part of this raw payload operation.
        if ($method === 'delete') {
            $query = $this->query->getQuery();

            if ($this->eager || $this->latestOnly() || $parameters !== [] || $query->wheres || $query->limit !== null
                || $query->offset !== null || $query->groupLimit !== null || $query->joins || $query->unions) {
                throw new BadMethodCallException('Unsupported filtered verified version relation delete.');
            }

            if (! $this->parent->exists) {
                return 0;
            }
            VersionRelationScope::assertHydrated($this->parent);

            return (new VersionStore)->query($this->parent)->toBase()->delete();
        }

        self::assertSupportedCall($method, $parameters);

        return parent::__call($method, $parameters);
    }

    abstract protected function latestOnly(): bool;

    public function addConstraints(): void
    {
        if (! static::$constraints) {
            $this->query = VersionRelationScope::empty();

            return;
        }

        $this->query = VersionRelationScope::direct($this->query, $this->parent, $this->latestOnly());
    }

    /** @param array<array-key,TParent> $models */
    public function addEagerConstraints(array $models): void
    {
        $nested = $this->query->getEagerLoads();
        [$this->query, $this->verifiedParents] = VersionRelationScope::eager($models, $this->latestOnly());
        $this->query->setEagerLoads($nested);
        $this->verifiedFrom = $this->query->getQuery()->from;
        $this->eager = true;
    }

    /**
     * @param array<string> $columns
     * @return Collection<int,ModelVersion>
     */
    public function get($columns = ['*']): Collection
    {
        self::assertFullProjection($columns);

        return $this->query->get($columns);
    }

    /** @param array<string> $columns */
    public function first($columns = ['*']): ?ModelVersion
    {
        self::assertFullProjection($columns);

        return $this->query->first($columns);
    }

    /** @param array<string> $columns */
    public function sole($columns = ['*']): ModelVersion
    {
        self::assertFullProjection($columns);

        return parent::sole($columns);
    }

    /** @return Collection<int,ModelVersion> */
    public function getEager(): Collection
    {
        $query = $this->query->getQuery();

        if (! $this->eager || $query->from !== $this->verifiedFrom || $query->joins || $query->unions
            || $query->groups || $query->havings || $query->limit !== null || $query->offset !== null
            || $query->groupLimit !== null || (! in_array($query->columns, [null, ['*'], ['model_versions.*']], true))) {
            throw new BadMethodCallException('Unsupported verified version eager query composition.');
        }

        return $this->query->get();
    }

    /**
     * @param array<array-key,TParent> $models
     * @param Collection<int,ModelVersion> $results
     * @return array<array-key,TParent>
     */
    public function match(array $models, Collection $results, $relation): array
    {
        $groups = [];

        foreach ($results as $version) {
            $proof = VersionRelationScope::proof($version);

            if (! in_array($proof, $this->verifiedParents, true)) {
                throw new RuntimeException('Unexpected version eager reference.');
            }
            $key = serialize($proof);
            $groups[$key][] = $version;
        }

        foreach ($models as $model) {
            $proof = $this->verifiedParents[spl_object_id($model)] ?? null;

            if ($proof === null) {
                continue;
            }
            $records = $groups[serialize($proof)] ?? [];

            if ($this->latestOnly() && count($records) > 1) {
                throw new RuntimeException('Verified latest version relation returned multiple rows.');
            }
            $model->setRelation($relation, $this->latestOnly() ? ($records[0] ?? null) : $this->related->newCollection($records));
        }

        return $models;
    }

    /** @param Builder<ModelVersion> $query @param Builder<Model> $parentQuery */
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*']): never
    {
        throw new BadMethodCallException('Correlated version relation count/existence is unsupported; query a verified concrete subject.');
    }

    /** @param array<array-key,mixed> $parameters */
    private static function assertSupportedCall(string $method, array $parameters): void
    {
        if ($method === 'select') {
            $columns = is_array($parameters[0] ?? null) ? $parameters[0] : $parameters;
            self::assertFullProjection($columns);
        }

        if (in_array($method, ['addSelect', 'selectRaw', 'selectSub'], true)) {
            throw new BadMethodCallException('Verified version relation requires complete proof columns.');
        }

        if (str_starts_with(mb_strtolower($method), 'orwhere') || in_array($method, ['from', 'fromRaw', 'fromSub', 'join', 'joinSub', 'union', 'unionAll'], true)) {
            throw new BadMethodCallException('Unsupported verified version relation query widening.');
        }

        $terminalProjection = [
            'firstOrFail' => 0, 'firstOr' => 0,
            'find'        => 1, 'findOrFail' => 1, 'findMany' => 1, 'findOr' => 1,
            'paginate'    => 1, 'simplePaginate' => 1, 'cursorPaginate' => 1,
        ];

        if (isset($terminalProjection[$method])) {
            $columns = $parameters['columns'] ?? $parameters[$terminalProjection[$method]] ?? ['*'];
            self::assertFullProjection(is_string($columns) ? [$columns] : (is_array($columns) ? $columns : []));
        } elseif (! in_array($method, [
            'select', 'where', 'whereRaw', 'whereIn', 'whereNotIn', 'whereNull', 'whereNotNull', 'whereBetween',
            'whereDate', 'whereKey', 'whereKeyNot', 'orderBy', 'orderByDesc', 'reorder', 'latest', 'oldest',
            'with', 'without', 'count', 'exists', 'doesntExist', 'pluck', 'value', 'max', 'min', 'sum', 'avg',
            'offset', 'skip',
        ], true)) {
            throw new BadMethodCallException('Unsupported verified version relation query composition.');
        }
    }

    /** @param array<array-key,mixed> $columns */
    private static function assertFullProjection(array $columns): void
    {
        if (! in_array($columns, [['*'], ['model_versions.*']], true)) {
            throw new BadMethodCallException('Verified version relation requires complete proof columns.');
        }
    }
}
