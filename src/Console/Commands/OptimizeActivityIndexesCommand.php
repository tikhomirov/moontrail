<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Support\ActivityIndexStatements;
use MoonShine\MoonTrail\Support\ActivityRuntime;
use Throwable;

/**
 * Идемпотентное создание индексов для таблицы активностей.
 *
 * На PostgreSQL используется CREATE INDEX CONCURRENTLY — команда не должна
 * запускаться внутри транзакции (из миграций): CONCURRENTLY в блоке запрещён.
 */
final class OptimizeActivityIndexesCommand extends Command
{
    protected $signature = 'moontrail:optimize-activity-indexes
                            {--check : Report existing and missing indexes without changing the schema}';

    protected $description = 'Create performance indexes for the activity log table (idempotent)';

    public function handle(): int
    {
        if (ActivityRuntime::current()->resolvedDriver === 'none') {
            $this->info('Activity backend is disabled — nothing to do.');

            return self::SUCCESS;
        }
        $table = $this->resolveTable();
        $driver = (string) DB::connection()->getDriverName();

        $statements = ActivityIndexStatements::forDriver($driver, $table);

        if ($statements === []) {
            $this->info("No index statements for driver '{$driver}' — nothing to do.");

            return self::SUCCESS;
        }

        if ((bool) $this->option('check')) {
            return $this->check($table, $statements);
        }

        if ($driver === 'pgsql' && DB::transactionLevel() > 0) {
            $this->warn('Active transaction detected on pgsql. CREATE INDEX CONCURRENTLY cannot run inside a transaction; run the command via artisan, not from migrations.');

            return self::FAILURE;
        }

        return $this->apply($table, $statements);
    }

    /**
     * Таблица из активного драйвера чтения; при сбое — fallback на activitylog-конфиг.
     *
     * @return non-empty-string
     */
    private function resolveTable(): string
    {
        try {
            $class = app(ActivityQueryContract::class)->modelClass();
            $table = (new $class)->getTable();

            return $table !== '' ? $table : $this->fallbackTable();
        } catch (Throwable) {
            return $this->fallbackTable();
        }
    }

    /**
     * @return non-empty-string
     */
    private function fallbackTable(): string
    {
        $table = config('activitylog.table_name', 'activity_log');

        return is_string($table) && $table !== '' ? $table : 'activity_log';
    }

    /**
     * @param list<array{name: string, sql: string, kind: string}> $statements
     */
    private function check(string $table, array $statements): int
    {
        $this->info("Activity table: {$table}");

        $existing = collect(Schema::getIndexes($table))->pluck('name')->all();

        foreach ($statements as $statement) {
            if ($statement['kind'] === 'extension') {
                $this->line("Requires extension: {$statement['name']}");

                continue;
            }

            if (in_array($statement['name'], $existing, true)) {
                $this->line("Exists: {$statement['name']}");

                continue;
            }

            $this->warn("Missing: {$statement['name']}");
        }

        return self::SUCCESS;
    }

    /**
     * @param list<array{name: string, sql: string, kind: string}> $statements
     */
    private function apply(string $table, array $statements): int
    {
        $trigramAvailable = true;
        $failures = 0;

        $existing = collect(Schema::getIndexes($table))->pluck('name')->all();

        foreach ($statements as $statement) {
            $kind = $statement['kind'];

            if ($kind === 'extension') {
                $trigramAvailable = $this->runExtension($statement['name'], $statement['sql']);
                $failures += $trigramAvailable ? 0 : 1;

                continue;
            }

            if ($kind === 'gin' && ! $trigramAvailable) {
                $this->warn("Skipped: {$statement['name']} (pg_trgm extension is not available)");

                continue;
            }

            $error = $this->runStatement($statement, in_array($statement['name'], $existing, true));
            $failures += $error === null ? 0 : 1;
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Создаёт расширение pg_trgm; false при неудаче (trigram-индексы будут пропущены).
     */
    private function runExtension(string $name, string $sql): bool
    {
        try {
            DB::statement($sql);
            $this->line("Extension ready: {$name}");

            return true;
        } catch (Throwable $e) {
            $this->warn("Skipped trigram indexes: cannot create extension {$name} — {$e->getMessage()}");

            return false;
        }
    }

    /**
     * Выполняет одно утверждение; возвращает null при успехе/пропуске, иначе текст ошибки.
     *
     * @param array{name: string, sql: string, kind: string} $statement
     */
    private function runStatement(array $statement, bool $alreadyExists): ?string
    {
        if ($alreadyExists) {
            $this->line("Already exists: {$statement['name']}");

            return null;
        }

        try {
            DB::statement($statement['sql']);
            $this->info("Created: {$statement['name']}");

            return null;
        } catch (Throwable $e) {
            $this->error("Error: {$statement['name']} — {$e->getMessage()}");

            return $e->getMessage();
        }
    }
}
