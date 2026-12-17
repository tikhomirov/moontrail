<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * statement_timeout-гвард для тяжёлых незакэшированных запросов.
 *
 * Работает только на PostgreSQL: перед вычислением выставляет
 * SET statement_timeout = '<N>s', после — сбрасывает в 0 (в finally).
 * Отсутствие прав на SET не должно ломать страницу: сбои самих SET
 * глотаются, вычисление выполняется без гварда.
 */
final class QueryGuard
{
    /**
     * Выполняет $compute, ограничивая длительность запросов на уровне БД.
     *
     * @return mixed результат $compute
     */
    public static function withStatementTimeout(Closure $compute): mixed
    {
        $seconds = MoonTrailConfig::statementTimeoutSeconds();

        if ($seconds <= 0 || self::driverName() !== 'pgsql') {
            return $compute();
        }

        if (! self::applyTimeout($seconds)) {
            // Нет прав на SET — выполняем запрос без гварда.
            return $compute();
        }

        try {
            return $compute();
        } finally {
            self::applyTimeout(0);
        }
    }

    private static function applyTimeout(int $seconds): bool
    {
        try {
            DB::statement($seconds > 0 ? "SET statement_timeout = '{$seconds}s'" : 'SET statement_timeout = 0');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private static function driverName(): string
    {
        return (string) DB::connection()->getDriverName();
    }
}
