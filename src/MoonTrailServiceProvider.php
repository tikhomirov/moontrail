<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use MoonShine\Contracts\Core\DependencyInjection\CoreContract;
use MoonShine\Contracts\Core\ResourceContract;
use MoonShine\MoonTrail\Activity\DatabaseActivityQuery;
use MoonShine\MoonTrail\Activity\NullActivityQuery;
use MoonShine\MoonTrail\Activity\SpatieActivityQuery;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityDetailModal;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityDiffModal;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityIndex;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityTimeline;
use MoonShine\MoonTrail\Adapters\Livewire\Components\ActivityTimelineModal;
use MoonShine\MoonTrail\Console\Commands\InstallMoonTrailCommand;
use MoonShine\MoonTrail\Console\Commands\OptimizeActivityIndexesCommand;
use MoonShine\MoonTrail\Console\Commands\PrepareActivityCommand;
use MoonShine\MoonTrail\Console\Commands\PruneMoonTrailCommand;
use MoonShine\MoonTrail\Contracts\ActivityFilterOptionsContract;
use MoonShine\MoonTrail\Contracts\ActivityFormatterContract;
use MoonShine\MoonTrail\Contracts\ActivityLoggerContract;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Contracts\ActivityQueryUiContract;
use MoonShine\MoonTrail\Contracts\ConfirmedRollbackContract;
use MoonShine\MoonTrail\Contracts\DiffRendererContract;
use MoonShine\MoonTrail\Contracts\ModelBackedActivityQueryContract;
use MoonShine\MoonTrail\Contracts\RollbackStrategyContract;
use MoonShine\MoonTrail\Contracts\VersionManagerContract;
use MoonShine\MoonTrail\Diff\DefaultActivityFormatter;
use MoonShine\MoonTrail\Diff\HtmlDiffRenderer;
use MoonShine\MoonTrail\Logging\DatabaseActivityLogger;
use MoonShine\MoonTrail\Logging\NullActivityLogger;
use MoonShine\MoonTrail\Logging\ProtectedSpatieLogger;
use MoonShine\MoonTrail\Logging\SpatieActivityLogger;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Support\ActivityFilterOptionsProvider;
use MoonShine\MoonTrail\Support\ActivityModelResolver;
use MoonShine\MoonTrail\Support\ActivityRecordFactory;
use MoonShine\MoonTrail\Support\ActivityRuntime;
use MoonShine\MoonTrail\Support\ActivityRuntimeResolver;
use MoonShine\MoonTrail\Support\MigrationPaths;
use MoonShine\MoonTrail\Support\MoonShineUiSupport;
use MoonShine\MoonTrail\Support\MoonTrailConfig;
use MoonShine\MoonTrail\Support\MoonTrailLogger;
use MoonShine\MoonTrail\Support\ObserverRegistrar;
use MoonShine\MoonTrail\Versioning\ConfirmedRollback;
use MoonShine\MoonTrail\Versioning\RollbackAuthorizationResolver;
use MoonShine\MoonTrail\Versioning\RollbackService;
use MoonShine\MoonTrail\Versioning\VersionManager;
use RuntimeException;
use Spatie\Activitylog\ActivityLogger;
use Spatie\Activitylog\Models\Activity;
use Throwable;

final class MoonTrailServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->resolveLegacyUiAdapter();
        $this->mergeConfigFrom(__DIR__ . '/../config/moontrail.php', 'moontrail');

        $this->app->bind(DiffRendererContract::class, HtmlDiffRenderer::class);
        $this->app->bind(VersionManagerContract::class, VersionManager::class);
        $this->app->bind(RollbackStrategyContract::class, RollbackService::class);
        $this->app->bind(ConfirmedRollbackContract::class, ConfirmedRollback::class);
        $this->app->bind(ActivityFormatterContract::class, DefaultActivityFormatter::class);
        $this->app->bind(ActivityFilterOptionsContract::class, ActivityFilterOptionsProvider::class);
        $this->app->singleton(MoonTrailLogger::class);
        $this->app->singleton(RollbackAuthorizationResolver::class);
        $this->app->bind(ActivityModelResolver::class);
        $this->registerActivityRuntime();
        $this->app->singleton(ActivityRecordFactory::class);

        $this->registerActivityLogger();
        $this->registerActivityQuery();
        $this->registerModelBackedActivityQuery();
        $this->registerActivityQueryUi();
    }

    public function boot(): void
    {
        if (! in_array(config('moontrail.ui_adapter'), ['headless', 'moonshine', 'livewire'], true)) {
            throw new RuntimeException('Unsupported moontrail.ui_adapter.');
        }

        if (config('moontrail.ui_adapter') === 'moonshine' && ! $this->app->make(MoonShineUiSupport::class)->available()) {
            throw new RuntimeException(MoonShineUiSupport::REQUIREMENT_MESSAGE);
        }

        // Core migrations auto-load; native migration paths are selected at application boot.
        $this->loadTranslationsFrom(__DIR__ . '/../lang', 'moontrail');

        // Общий namespace: только view'хи, не зависящие от UI-адаптера.
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'moontrail');

        if (config('moontrail.ui_adapter') === 'moonshine') {
            // MoonShine-вьюхи живут в отдельном namespace: `artisan view:cache`
            // компилирует все зарегистрированные namespace'ы, и в приложении без
            // moonshine их blade-теги (x-moonshine::*) ломали бы кэширование.
            $this->loadViewsFrom(__DIR__ . '/../resources/moonshine-views', 'moontrail-moonshine');
            $this->loadRoutesFrom(__DIR__ . '/../routes/moontrail.php');
        }

        if (config('moontrail.ui_adapter') !== 'headless') {
            $this->warnAboutTailwindDependency();
        }

        if (config('moontrail.ui_adapter') === 'moonshine') {
            $this->registerResource();
        }

        if (config('moontrail.ui_adapter') === 'livewire' && ! class_exists(Livewire::class)) {
            throw new RuntimeException('MoonTrail Livewire UI requires livewire/livewire.');
        }

        if (config('moontrail.ui_adapter') === 'livewire') {
            Livewire::component('moontrail-timeline', ActivityTimeline::class);
            Livewire::component('moontrail-timeline-modal', ActivityTimelineModal::class);
            Livewire::component('moontrail-diff-modal', ActivityDiffModal::class);
            Livewire::component('moontrail-detail-modal', ActivityDetailModal::class);
            Livewire::component('moontrail-index', ActivityIndex::class);
        }

        if (class_exists(Activity::class)) {
            $this->app->extend(ActivityLogger::class, fn (ActivityLogger $logger): ActivityLogger => $logger::class === ActivityLogger::class
                ? $this->app->make(ProtectedSpatieLogger::class)
                : $logger);
        }

        $this->registerAutoTracking();
        $this->registerModelVersionActivityResolver();
        $this->validateCustomModeBindings();

        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallMoonTrailCommand::class,
                PrepareActivityCommand::class,
                OptimizeActivityIndexesCommand::class,
                PruneMoonTrailCommand::class,
            ]);

            $this->publishes([
                __DIR__ . '/../config/moontrail.php' => config_path('moontrail.php'),
            ], 'moontrail-config');

            $core = MigrationPaths::core();
            $native = MigrationPaths::native();
            $selected = ActivityRuntime::current()->resolvedDriver === 'database' ? [...$core, ...$native] : $core;
            $this->publishes(MigrationPaths::publishMap($selected), 'moontrail-versions');
            $this->publishes(MigrationPaths::publishMap($native), 'moontrail-native-activity');
            $this->loadMigrationsFrom(array_map(MigrationPaths::path(...), $selected));

            $this->publishes([
                __DIR__ . '/../resources/views'           => resource_path('views/vendor/moontrail'),
                __DIR__ . '/../resources/moonshine-views' => resource_path('views/vendor/moontrail-moonshine'),
            ], 'moontrail-views');

            $this->publishes([
                __DIR__ . '/../lang' => lang_path('vendor/moontrail'),
            ], 'moontrail-lang');

            $this->publishes([
                __DIR__ . '/../resources/assets' => public_path('vendor/moontrail'),
            ], 'moontrail-assets');
        }
    }

    /** Legacy published arrays may opt into a supported MoonShine installation.
     * A fresh installation (no published array) always keeps the headless default.
     */
    private function resolveLegacyUiAdapter(): void
    {
        $appConfig = config('moontrail');

        if (! is_array($appConfig) || array_key_exists('ui_adapter', $appConfig)) {
            return;
        }

        if ($this->app->make(MoonShineUiSupport::class)->available()) {
            config()->set('moontrail.ui_adapter', 'moonshine');

            return;
        }

        // A legacy config without a proven supported adapter must stay headless.
        try {
            Log::warning('Legacy MoonTrail config has no ui_adapter. Using headless UI; install a supported MoonShine version (^4.18.2 or ^5.0) and set ui_adapter explicitly if needed.');
        } catch (Throwable) {
            // Logging may not yet be available during application registration.
        }
    }

    private function registerActivityLogger(): void
    {
        $this->app->singleton(ActivityLoggerContract::class, function (): ActivityLoggerContract {
            $runtime = $this->app->make(ActivityRuntime::class);

            if ($runtime->resolvedDriver === 'custom') {
                throw $this->customModeBindingException(
                    missingBinding: ActivityLoggerContract::class,
                    runtime: $runtime,
                );
            }

            return match ($runtime->resolvedDriver) {
                'spatie'   => new SpatieActivityLogger,
                'database' => new DatabaseActivityLogger,
                'none'     => new NullActivityLogger,
                default    => throw new RuntimeException('Unsupported moontrail.activity_logger: ' . $runtime->resolvedDriver),
            };
        });
    }

    private function registerActivityQuery(): void
    {
        $this->app->singleton(ActivityQueryContract::class, function (): ActivityQueryContract {
            $runtime = $this->app->make(ActivityRuntime::class);

            if ($runtime->resolvedDriver === 'custom') {
                throw $this->customModeBindingException(
                    missingBinding: ActivityQueryContract::class,
                    runtime: $runtime,
                );
            }

            return match ($runtime->resolvedDriver) {
                'spatie'   => new SpatieActivityQuery,
                'database' => new DatabaseActivityQuery,
                'none'     => new NullActivityQuery,
                default    => throw new RuntimeException('Unsupported moontrail.activity_logger: ' . $runtime->resolvedDriver),
            };
        });
    }

    private function registerActivityRuntime(): void
    {
        $this->app->singleton(ActivityRuntimeResolver::class);

        $this->app->singleton(ActivityRuntime::class, fn (): ActivityRuntime => $this->app->make(ActivityRuntimeResolver::class)->resolve());
    }

    private function registerActivityQueryUi(): void
    {
        $this->app->singleton(ActivityQueryUiContract::class, function (): ActivityQueryUiContract {
            $query = $this->app->make(ActivityQueryContract::class);

            if (! $query instanceof ActivityQueryUiContract) {
                throw new RuntimeException(
                    'ActivityQueryUiContract is deprecated compatibility layer; ActivityQueryContract binding must implement it only for legacy custom integrations.',
                );
            }

            return $query;
        });
    }

    private function registerModelBackedActivityQuery(): void
    {
        $this->app->singleton(ModelBackedActivityQueryContract::class, function (): ModelBackedActivityQueryContract {
            $query = $this->app->make(ActivityQueryContract::class);

            if (! $query instanceof ModelBackedActivityQueryContract) {
                throw new RuntimeException(
                    'ModelBackedActivityQueryContract is deprecated compatibility layer; ActivityQueryContract binding must implement it only for legacy custom integrations.',
                );
            }

            return $query;
        });
    }

    private function validateCustomModeBindings(): void
    {
        $runtime = $this->app->make(ActivityRuntime::class);

        if ($runtime->resolvedDriver !== 'custom') {
            return;
        }

        $this->assertCustomBinding(ActivityLoggerContract::class, $runtime);
        $this->assertCustomBinding(ActivityQueryContract::class, $runtime);
    }

    private function assertCustomBinding(string $binding, ActivityRuntime $runtime): void
    {
        try {
            $this->app->make($binding);
        } catch (Throwable $exception) {
            throw $this->customModeBindingException(
                missingBinding: $binding,
                runtime: $runtime,
                previous: $exception,
            );
        }
    }

    private function customModeBindingException(
        string $missingBinding,
        ActivityRuntime $runtime,
        ?Throwable $previous = null,
    ): RuntimeException {
        $requiredBindings = [
            ActivityLoggerContract::class,
            ActivityQueryContract::class,
        ];

        return new RuntimeException(
            sprintf(
                'MoonTrail custom mode binding error: configured_driver=%s; missing_binding=%s; required_bindings=%s',
                $runtime->configuredDriver,
                $missingBinding,
                implode(', ', $requiredBindings),
            ),
            previous: $previous,
        );
    }

    private function registerResource(): void
    {
        if (! MoonTrailConfig::resourceRegister()) {
            return;
        }

        /** @var class-string<ResourceContract> $resourceClass */
        $resourceClass = MoonTrailConfig::resourceClass();

        $register = static function (CoreContract $core) use ($resourceClass): void {
            $core->resources([$resourceClass]);
        };

        if ($this->app->resolved(CoreContract::class)) {
            $register($this->app->get(CoreContract::class));

            return;
        }

        $this->app->afterResolving(CoreContract::class, $register);
    }

    private function registerAutoTracking(): void
    {
        $this->app->booted(ObserverRegistrar::registerCurrent(...));
        $this->app->rebinding('events', static function ($app, $dispatcher): void {
            if ($dispatcher instanceof Dispatcher) {
                ObserverRegistrar::register($dispatcher);
            }
        });
    }

    private function registerModelVersionActivityResolver(): void
    {
        ModelVersion::resolveActivityModelUsing(static function (): string {
            /** @var class-string<Model> $activityModelClass */
            $activityModelClass = app(ActivityModelResolver::class)->resolveModelClass();

            return $activityModelClass;
        });
    }

    private function warnAboutTailwindDependency(): void
    {
        if (! $this->app->environment('local')) {
            return;
        }

        if (! MoonTrailConfig::uiWarnIfTailwindMissing()) {
            return;
        }

        $requiredPaths = [
            'vendor/tikhomirov/moontrail/resources/**/*.blade.php',
            'vendor/tikhomirov/moontrail/src/**/*.php',
        ];

        $tailwindConfigFiles = [
            base_path('tailwind.config.js'),
            base_path('tailwind.config.cjs'),
            base_path('tailwind.config.mjs'),
            base_path('tailwind.config.ts'),
        ];

        $tailwindConfigPath = null;

        foreach ($tailwindConfigFiles as $path) {
            if (file_exists($path)) {
                $tailwindConfigPath = $path;
                break;
            }
        }

        if ($tailwindConfigPath === null) {
            Log::warning('MoonShine Logs UI requires Tailwind CSS in the host app. Tailwind config file was not found.', [
                'expected_content_paths' => $requiredPaths,
                'disable_warning_config' => 'moontrail.ui.warn_if_tailwind_missing',
            ]);

            return;
        }

        $configContent = file_get_contents($tailwindConfigPath);

        if (! is_string($configContent)) {
            return;
        }

        $hasViewsPath = str_contains($configContent, 'vendor/tikhomirov/moontrail/resources');
        $hasSourcePath = str_contains($configContent, 'vendor/tikhomirov/moontrail/src');

        if ($hasViewsPath && $hasSourcePath) {
            return;
        }

        $missing = [];

        if (! $hasViewsPath) {
            $missing[] = $requiredPaths[0];
        }

        if (! $hasSourcePath) {
            $missing[] = $requiredPaths[1];
        }

        Log::warning('MoonShine Logs UI may render incorrectly. Add package paths to Tailwind content in host app.', [
            'tailwind_config'        => $tailwindConfigPath,
            'missing_content_paths'  => $missing,
            'disable_warning_config' => 'moontrail.ui.warn_if_tailwind_missing',
        ]);
    }
}
