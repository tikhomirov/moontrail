<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Logging;

use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Support\ActivityRuntime;
use MoonShine\MoonTrail\Support\RestoreEvent;
use MoonShine\MoonTrail\Support\SpatiePrivacyBoundary;
use MoonShine\MoonTrail\Support\TrackingSuppression;
use MoonShine\MoonTrail\Traits\HasMoonTrailActivity;
use Spatie\Activitylog\ActivityLogger;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Stock logger augmentation. Establish package-trait provenance before
 * tapActivity can mutate properties or association; external writers keep
 * normal upstream behavior.
 */
final class ProtectedSpatieLogger extends ActivityLogger
{
    public function loggingDisabled(): bool
    {
        return $this->logStatus->disabled();
    }

    public function performedOn(Model $model): static
    {
        parent::performedOn($model);

        $traits = class_uses_recursive($model);

        if (in_array(HasMoonTrailActivity::class, $traits, true) && in_array(LogsActivity::class, $traits, true)) {
            SpatiePrivacyBoundary::markTrait($this->getActivity(), $model);
        }

        return $this;
    }

    public function log(string $description): ?ActivityContract
    {
        if ($this->logStatus->disabled()) {
            return null;
        }
        $activity = $this->getActivity();
        $subject = $activity instanceof Activity ? SpatiePrivacyBoundary::markedSubject($activity) : null;

        if (! $activity instanceof Activity || ! $subject instanceof Model) {
            return parent::log($description);
        }

        try {
            // Package-trait independent Spatie writes are only active in effective Spatie mode.
            // Raw package-owned direct logger writes can still be explicitly requested by trusted host code.
            $packageTrait = SpatiePrivacyBoundary::isTrait($activity);

            if ($packageTrait && (ActivityRuntime::current()->resolvedDriver !== 'spatie' || TrackingSuppression::suppresses($subject)
                || (method_exists($subject, 'shouldMoonTrailLogActivity') && ! $subject->shouldMoonTrailLogActivity())
                || ($activity->event === 'updated' && RestoreEvent::internalUpdate($subject)))) {
                return null;
            }
            // Preserve upstream description/tap behavior, but enforce the package boundary
            // even after model listeners are flushed or a dispatcher is replaced.
            $activity->description = $this->replacePlaceholders($activity->description ?? $description, $activity);

            if (isset($activity->subject) && method_exists($activity->subject, 'tapActivity')) {
                $this->tap([$activity->subject, 'tapActivity'], $activity->event ?? '');
            }
            SpatiePrivacyBoundary::sanitize($activity);
            $activity->save();

            return $activity;
        } finally {
            SpatiePrivacyBoundary::forget($activity);
            $this->activity = null;
        }
    }
}
