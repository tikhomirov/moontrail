<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Distinguish Eloquent's internal restore save from an independent updated event. */
final class RestoreEvent
{
    public static function internalUpdate(Model $model): bool
    {
        if (! in_array(SoftDeletes::class, class_uses_recursive($model), true)) {
            return false;
        }
        // Eloquent has no matching "restore failed" event. Inspect the active call
        // only (no arguments or retained marker), including a restore whose nested
        // host save already synchronized its dirty attributes. The stock restore's
        // direct save call is different from any independent save inside a listener.
        $frames = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS);

        foreach ($frames as $index => $frame) {
            if (($frame['object'] ?? null) !== $model || $frame['function'] !== 'save') {
                continue;
            }
            $next = $frames[$index + 1] ?? [];

            while (($next['object'] ?? null) === $model && $next['function'] === 'save') {
                $index++;
                $next = $frames[$index + 1] ?? [];
            }

            return ($next['object'] ?? null) === $model && $next['function'] === 'restore';
        }

        return false;
    }
}
