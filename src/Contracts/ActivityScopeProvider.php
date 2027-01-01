<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * Trusted host discovery source. Every candidate is separately authorized by MoonTrail.
 * This is not a restrictive ACL for explicit record lookups.
 */
interface ActivityScopeProvider
{
    /** @return iterable<mixed> Finite sequence of ['type' => canonical morph type, 'id' => model key]. */
    public function subjects(Model $actor): iterable;
}
