<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use MoonShine\MoonTrail\Models\ModelVersion;

/**
 * @template TParent of Model
 *
 * @extends MorphOne<ModelVersion,TParent>
 */
final class VerifiedLatestVersion extends MorphOne
{
    /** @use VerifiedVersionRelation<TParent> */
    use VerifiedVersionRelation;

    protected function latestOnly(): bool
    {
        return true;
    }
}
