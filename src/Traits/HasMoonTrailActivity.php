<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use MoonShine\MoonTrail\Exceptions\PrivacyPolicyException;
use MoonShine\MoonTrail\Logging\ProtectedSpatieLogger;
use MoonShine\MoonTrail\Support\ObserverRegistrar;
use MoonShine\MoonTrail\Support\SpatieTraitLifecycle;
use RuntimeException;
use Spatie\Activitylog\ActivityLogger;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Provides Spatie activity log integration (LogsActivity + default options).
 * Optional — only useful when using the Spatie logger backend.
 *
 * @mixin Model
 */
trait HasMoonTrailActivity
{
    public function getActivitylogOptions(): LogOptions
    {
        $this->ensureSpatieInstalled();

        return $this->activityLogOptions();
    }

    /** The independent stock trait explicitly chose this semantic event. */
    public function moonTrailRecordsSpatieEvent(string $event): bool
    {
        return in_array(LogsActivity::class, class_uses_recursive($this), true)
            && static::eventsToBeRecorded()->contains($event);
    }

    protected static function bootHasMoonTrailActivity(): void
    {
        if (in_array(LogsActivity::class, class_uses_recursive(static::class), true)
            && (config('activitylog.activity_model', Activity::class) !== Activity::class
                || ! app(ActivityLogger::class) instanceof ProtectedSpatieLogger)) {
            throw new PrivacyPolicyException;
        }

        ObserverRegistrar::registerCurrent();
    }

    protected function initializeHasMoonTrailActivity(): void
    {
        ObserverRegistrar::registerCurrent();

        if (SpatieTraitLifecycle::stockBoot(static::class) && ! SpatieTraitLifecycle::normalize(static::class)
            && static::getEventDispatcher() instanceof Dispatcher) {
            // flushEventListeners or a fresh dispatcher removed the stock hooks. The
            // trait boot has completed; reattach only when no stock hooks remain.
            static::bootLogsActivity();
        }
    }

    protected function activityLogOptions(): LogOptions
    {
        $this->ensureSpatieInstalled();

        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->setDescriptionForEvent(
                fn (string $event): string => class_basename(static::class) . " was {$event}",
            );
    }

    private function ensureSpatieInstalled(): void
    {
        if (! class_exists(LogOptions::class)) {
            throw new RuntimeException(
                'HasMoonTrailActivity requires spatie/laravel-activitylog. Use HasMoonTrailVersioning instead.',
            );
        }
    }
}
