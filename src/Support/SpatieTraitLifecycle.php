<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use ReflectionFunction;
use ReflectionMethod;
use Spatie\Activitylog\Traits\LogsActivity;

/** Stock Spatie v4's trait registers anonymous model-event callbacks. Preserve one of each. */
final class SpatieTraitLifecycle
{
    /** @param class-string<Model> $class */
    public static function stockBoot(string $class): bool
    {
        if (! in_array(LogsActivity::class, class_uses_recursive($class), true) || ! method_exists($class, 'bootLogsActivity')) {
            return false;
        }
        $stock = new ReflectionMethod(LogsActivity::class, 'bootLogsActivity');
        $actual = new ReflectionMethod($class, 'bootLogsActivity');

        return $stock->getFileName() === $actual->getFileName() && $stock->getStartLine() === $actual->getStartLine();
    }

    /** @param class-string<Model> $class */
    public static function normalize(string $class): bool
    {
        $dispatcher = $class::getEventDispatcher();

        if (! $dispatcher instanceof Dispatcher || ! self::stockBoot($class)) {
            return false;
        }
        $registered = false;

        foreach ($dispatcher->getRawListeners() as $name => $listeners) {
            if (! is_array($listeners) || ! str_starts_with($name, 'eloquent.') || ! str_ends_with($name, ': ' . $class)) {
                continue;
            }
            $seen = [];
            $clean = [];

            foreach ($listeners as $listener) {
                $signature = self::stockSignature($listener);

                if ($signature !== null) {
                    $registered = true;

                    if (isset($seen[$signature])) {
                        continue;
                    }
                    $seen[$signature] = true;
                }
                $clean[] = $listener;
            }

            if (count($clean) !== count($listeners)) {
                // Rebuild this exact event only, preserving every unrelated listener and its order.
                $dispatcher->forget($name);

                foreach ($clean as $listener) {
                    $dispatcher->listen($name, $listener);
                }
            }
        }

        return $registered;
    }

    public static function hasListener(Model $model, string $event): bool
    {
        $dispatcher = $model::getEventDispatcher();

        if (! $dispatcher instanceof Dispatcher || ! self::stockBoot($model::class)) {
            // Unknown external writer shape: never risk adding another writer.
            return true;
        }

        $listeners = $dispatcher->getRawListeners()['eloquent.' . $event . ': ' . $model::class] ?? [];

        if (! is_array($listeners)) {
            return true;
        }

        foreach ($listeners as $listener) {
            if (self::stockSignature($listener) !== null) {
                return true;
            }
        }

        return false;
    }

    private static function stockSignature(mixed $listener): ?string
    {
        if (! $listener instanceof Closure) {
            return null;
        }
        $boot = new ReflectionMethod(LogsActivity::class, 'bootLogsActivity');
        $closure = new ReflectionFunction($listener);

        if ($closure->getFileName() !== $boot->getFileName() || $closure->getStartLine() < $boot->getStartLine() || $closure->getEndLine() > $boot->getEndLine()) {
            return null;
        }
        // The trait's updating capture hook and an explicitly requested updating
        // log event are distinct callbacks on the same event, not duplicates.
        $event = $closure->getStaticVariables()['eventName'] ?? '';

        return $closure->getStartLine() . ':' . $closure->getEndLine() . ':' . (is_string($event) ? $event : '');
    }
}
