<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Contracts;

use Illuminate\Database\Eloquent\Model;

/** Optional host-owned context (e.g. active tenant/project). Never implement using unverified client data. */
interface RollbackContextProvider
{
    public function context(Model $actor, Model $subject): string;
}
