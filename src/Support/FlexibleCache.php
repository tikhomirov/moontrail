<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Closure;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Обёртка над Cache::flexible с graceful fallback.
 *
 * Cache::flexible появился в Laravel 11.16, а пакет поддерживает
 * illuminate ^11.0. Проверка идёт по Repository (не по фасаду:
 * method_exists на фасаде всегда возвращает false).
 */
final class FlexibleCache
{
    /**
     * Читает значение из кэша с окнами fresh/stale, при промахе вычисляет
     * через $compute и записывает результат.
     *
     * @template TValue
     *
     * @param Closure(): TValue $compute
     * @return TValue|null
     */
    public static function remember(string $key, int $freshTtl, int $staleTtl, Closure $compute): mixed
    {
        if (self::supportsFlexible()) {
            return Cache::flexible($key, [$freshTtl, $staleTtl], $compute);
        }

        return Cache::remember($key, max(1, $freshTtl), $compute);
    }

    private static function supportsFlexible(): bool
    {
        // Реальная проверка: у Laravel 11.0–11.15 flexible нет, у 12/13 есть.
        // Larastan считает её всегда true, опираясь на установленную версию.
        // @phpstan-ignore function.alreadyNarrowedType
        return method_exists(Repository::class, 'flexible');
    }
}
