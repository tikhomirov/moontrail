<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Relations;

use BadMethodCallException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Provenance\ActivityProvenance;

/**
 * Trusted raw single-version relationship. Arbitrary query composition/eager numeric joins cannot prove provenance.
 *
 * @extends BelongsTo<Model,ModelVersion>
 */
final class VerifiedVersionActivity extends BelongsTo
{
    /** @param array<array-key,mixed> $parameters */
    public function __call($method, $parameters): never
    {
        throw new BadMethodCallException('Version activity relation query composition is unsupported.');
    }

    public function getResults(): ?Model
    {
        return (new ActivityProvenance)->rawVerifiedActivity($this->child);
    }

    /** @param array<string> $columns */
    public function first($columns = ['*']): ?Model
    {
        return $this->getResults();
    }

    /**
     * @param array<string> $columns
     * @return Collection<int,Model>
     */
    public function get($columns = ['*']): Collection
    {
        $activity = $this->getResults();

        return $this->related->newCollection($activity instanceof Model ? [$activity] : []);
    }

    /** @return Collection<int,Model> */
    public function getEager(): Collection
    {
        // Eloquent's dictionary matches bare numeric FK values, which is not an immutable proof.
        return $this->related->newCollection();
    }

    /**
     * @param Builder<Model> $query
     * @param Builder<ModelVersion> $parentQuery
     */
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*']): never
    {
        throw new BadMethodCallException('Version activity relation query composition is unsupported.');
    }
}
