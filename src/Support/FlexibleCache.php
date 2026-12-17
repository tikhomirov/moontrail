<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Closure;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Throwable;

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

    /**
     * SWR с координацией при полном промахе: тяжёлое вычисление выполняет
     * один процесс под атомарным локом, остальные читают кэш или ждут.
     * Без Redis-локов (array/file store) — деградация к обычному remember.
     *
     * @template TValue
     *
     * @param Closure(): TValue $compute
     * @return TValue|null
     */
    public static function rememberWithLock(string $key, int $freshTtl, int $staleTtl, Closure $compute): mixed
    {
        if (! self::supportsFlexible()) {
            return self::remember($key, $freshTtl, $staleTtl, $compute);
        }

        return Cache::flexible($key, [$freshTtl, $staleTtl], static function () use ($key, $compute): mixed {
            $cached = Cache::get($key);

            if ($cached !== null) {
                return $cached;
            }

            $lock = Cache::lock('moontrail:compute:' . md5($key), 120);

            try {
                if ($lock->get()) {
                    return $compute();
                }

                // Лок занят: победитель уже считает. Ждём его результат.
                $lock->block(90);

                $cached = Cache::get($key);

                return $cached ?? $compute();
            } catch (Throwable) {
                // Локи недоступны или таймаут ожидания — считаем сами,
                // чтобы не ломать страницу.
                return $compute();
            } finally {
                try {
                    $lock->release();
                } catch (Throwable) {
                    // release не должен ломать результат вычисления.
                }
            }
        });
    }

    private static function supportsFlexible(): bool
    {
        // Реальная проверка: у Laravel 11.0–11.15 flexible нет, у 12/13 есть.
        // Larastan считает её всегда true, опираясь на установленную версию.
        // @phpstan-ignore function.alreadyNarrowedType
        return method_exists(Repository::class, 'flexible');
    }
}
