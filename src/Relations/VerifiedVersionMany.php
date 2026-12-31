<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use MoonShine\MoonTrail\Models\ModelVersion;

/**
 * @template TParent of Model
 *
 * @extends MorphMany<ModelVersion,TParent>
 */
final class VerifiedVersionMany extends MorphMany
{
    /** @use VerifiedVersionRelation<TParent> */
    use VerifiedVersionRelation;

    protected function latestOnly(): bool
    {
        return false;
    }
}
