<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use RuntimeException;
use Spatie\Activitylog\ActivitylogServiceProvider;
use Spatie\Activitylog\Models\Activity;

use function in_array;

final class ActivityRuntimeResolver
{
    public function resolve(?bool $spatieInstalled = null): ActivityRuntime
    {
        $configuredDriver = MoonTrailConfig::activityDriver();
        $resolvedDriver = $this->resolveDriver(configuredDriver: $configuredDriver, spatieInstalled: $spatieInstalled);
        $activityModel = $this->resolveActivityModel(resolvedDriver: $resolvedDriver);
        $configuredModel = config('moontrail.activity_model');

        if ($resolvedDriver === 'spatie' && config('activitylog.activity_model', Activity::class) !== Activity::class) {
            throw new RuntimeException('MoonTrail spatie driver requires the stock Spatie activity model. Use custom driver for other models.');
        }

        return new ActivityRuntime(
            configuredDriver: $configuredDriver,
            resolvedDriver: $resolvedDriver,
            activityModel: $activityModel,
            supportsModelDetail: in_array($resolvedDriver, ['spatie', 'database'], true),
            supportsDynamicFilterOptions: in_array($resolvedDriver, ['spatie', 'database'], true),
            configuredActivityModel: is_string($configuredModel) && is_subclass_of($configuredModel, Model::class) ? $configuredModel : null,
        );
    }

    private function resolveDriver(string $configuredDriver, ?bool $spatieInstalled): string
    {
        return match ($configuredDriver) {
            'auto'                       => $this->isSpatieInstalled($spatieInstalled) ? 'spatie' : 'database',
            'spatie'                     => $this->isSpatieInstalled($spatieInstalled) ? 'spatie' : throw new RuntimeException('MoonTrail spatie driver requires spatie/laravel-activitylog.'),
            'database', 'none', 'custom' => $configuredDriver,
            default                      => throw new RuntimeException('Unsupported moontrail.activity_logger: ' . $configuredDriver),
        };
    }

    /**
     * For built-in drivers the activity model is deterministic.
     * Custom mode defers to ActivityQueryContract::modelClass() at resolve time,
     * so we use MoonTrailActivity as a safe placeholder here.
     *
     * @return class-string<Model>
     */
    private function resolveActivityModel(string $resolvedDriver): string
    {
        return match ($resolvedDriver) {
            'spatie' => Activity::class,
            default  => MoonTrailActivity::class,
        };
    }

    private function isSpatieInstalled(?bool $spatieInstalled): bool
    {
        if ($spatieInstalled !== null) {
            return $spatieInstalled;
        }

        return class_exists(ActivitylogServiceProvider::class);
    }
}
