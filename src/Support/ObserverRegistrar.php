<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Contracts\Events\Dispatcher as DispatcherContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\MoonTrailObserver;
use MoonShine\MoonTrail\Traits\HasMoonTrailActivity;
use MoonShine\MoonTrail\Traits\HasMoonTrailVersioning;
use Spatie\Activitylog\Models\Activity;
use WeakMap;

/** One package wildcard per actual Laravel dispatcher; Eloquent per-model flush cannot remove it. */
final class ObserverRegistrar
{
    /** @var WeakMap<Dispatcher,true>|null */
    private static ?WeakMap $registered = null;

    public static function registerCurrent(): void
    {
        self::register(Model::getEventDispatcher());
    }

    public static function register(?DispatcherContract $dispatcher): void
    {
        // NullDispatcher from Model::withoutEvents must remain silent.
        if (! $dispatcher instanceof Dispatcher) {
            return;
        }
        self::$registered ??= new WeakMap;

        if (isset(self::$registered[$dispatcher]) && $dispatcher->hasListeners('eloquent.*')) {
            return;
        }
        self::$registered[$dispatcher] = true;
        $dispatcher->listen('eloquent.*', static function (string $name, array $payload) use ($dispatcher): void {
            $model = $payload[0] ?? null;

            if (! $model instanceof Model) {
                return;
            }
            $event = explode(': ', $name, 2)[0];

            if ($event === 'eloquent.creating' && $model instanceof Activity && $model::class === Activity::class) {
                SpatiePrivacyBoundary::sanitize($model);

                return;
            }
            $method = match ($event) {
                'eloquent.created'  => 'created',
                'eloquent.updated'  => 'updated',
                'eloquent.deleted'  => 'deleted',
                'eloquent.restored' => 'restored',
                default             => null,
            };

            if ($method === null || ! self::tracked($model)) {
                return;
            }
            // Trusted hosts may still explicitly use Model::observe(MoonTrailObserver::class).
            // Such an exact callback already dispatches this event; do not add a package duplicate.
            $listeners = $dispatcher->getRawListeners()[$name] ?? [];

            if (is_array($listeners) && in_array(MoonTrailObserver::class . '@' . $method, $listeners, true)) {
                return;
            }
            app(MoonTrailObserver::class)->{$method}($model);
        });
    }

    /** Package storage records are never business audit subjects, regardless of tracking configuration. */
    public static function isInternal(Model $model): bool
    {
        return $model instanceof MoonTrailActivity || $model instanceof ModelVersion || $model instanceof Activity;
    }

    private static function tracked(Model $model): bool
    {
        if (self::isInternal($model)) {
            return false;
        }
        $traits = class_uses_recursive($model);

        if (in_array(HasMoonTrailVersioning::class, $traits, true) || in_array(HasMoonTrailActivity::class, $traits, true)) {
            return true;
        }

        foreach (array_merge(MoonTrailConfig::autoTrackModels(), MoonTrailConfig::menuModels()) as $class) {
            if (self::configuredTracked($model, $class)) {
                return true;
            }
        }

        return false;
    }

    private static function configuredTracked(Model $model, mixed $class): bool
    {
        return is_string($class) && is_subclass_of($class, Model::class) && $model instanceof $class;
    }
}
