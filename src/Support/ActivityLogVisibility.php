<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final class ActivityLogVisibility
{
    /** Isolated logs require a per-subject, explicit ability even on direct ID reads. */
    public function allows(Model $actor, Model $subject, ?string $log): bool
    {
        return $log === null || ! in_array($log, MoonTrailConfig::isolatedLogNames(), true)
            || Gate::forUser($actor)->allows('viewMoonTrailIsolatedLog', [$subject, $log]);
    }
}
