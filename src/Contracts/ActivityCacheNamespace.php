<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Contracts;

use Illuminate\Database\Eloquent\Model;

/** Host-owned raw cache opt-in; never derive the revision from client input. */
interface ActivityCacheNamespace
{
    /**
     * Stable revision for the actual activity store, tenant, policy, global scopes and data generation.
     * Rotate on host writes, restore/rebind and scope changes; null bypasses shared caching.
     */
    public function revision(Model $activity): ?string;
}
