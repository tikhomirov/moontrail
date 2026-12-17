<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

/**
 * Чистый построитель DDL для индексов таблицы активностей.
 *
 * Без обращения к БД — драйвер и таблица приходят аргументами.
 * Возвращает список стейтментов с именем и типом, чтобы команда
 * `moontrail:optimize-activity-indexes` могла отчёты выводить поэлементно.
 */
final class ActivityIndexStatements
{
    /** @var list<string> Колонки trigram-индексов. */
    private const TRIGRAM_COLUMNS = ['description', 'event', 'subject_type', 'log_name'];

    /**
     * @param non-empty-string $table
     * @return list<array{name: string, sql: string, kind: 'extension'|'btree'|'gin'}>
     */
    public static function forDriver(string $driver, string $table): array
    {
        return match ($driver) {
            'pgsql'  => self::forPostgres($table),
            'sqlite' => self::forSqlite($table),
            default  => [],
        };
    }

    /**
     * PostgreSQL: CREATE INDEX CONCURRENTLY нельзя в транзакции, поэтому
     * каждое утверждение выполняется отдельным DB::statement.
     *
     * @return list<array{name: string, sql: string, kind: 'extension'|'btree'|'gin'}>
     */
    private static function forPostgres(string $table): array
    {
        /** @var non-empty-string $table */
        /** @var list<array{name: string, sql: string, kind: 'extension'|'btree'|'gin'}> $statements */
        $statements = [];

        $statements[] = [
            'name' => 'pg_trgm',
            'sql'  => 'CREATE EXTENSION IF NOT EXISTS pg_trgm',
            'kind' => 'extension',
        ];

        foreach (self::resolvedBtreeIndexes($table) as [$name, $columns]) {
            $statements[] = [
                'name' => $name,
                'sql'  => sprintf(
                    'CREATE INDEX CONCURRENTLY IF NOT EXISTS %s ON %s (%s)',
                    self::quote($name),
                    self::quote($table),
                    implode(', ', array_map(self::quote(...), $columns)),
                ),
                'kind' => 'btree',
            ];
        }

        foreach (self::TRIGRAM_COLUMNS as $column) {
            $name = $table . '_' . $column . '_trgm_idx';

            $statements[] = [
                'name' => $name,
                'sql'  => sprintf(
                    'CREATE INDEX CONCURRENTLY IF NOT EXISTS %s ON %s USING gin ((%s) gin_trgm_ops)',
                    self::quote($name),
                    self::quote($table),
                    self::quote($column),
                ),
                'kind' => 'gin',
            ];
        }

        return $statements;
    }

    /**
     * SQLite: только обычные btree-индексы; GIN/trigram не поддерживаются.
     *
     * @return list<array{name: string, sql: string, kind: 'btree'}>
     */
    private static function forSqlite(string $table): array
    {
        /** @var non-empty-string $table */
        /** @var list<array{name: string, sql: string, kind: 'btree'}> $statements */
        $statements = [];

        foreach (self::resolvedBtreeIndexes($table) as [$name, $columns]) {
            $statements[] = [
                'name' => $name,
                'sql'  => sprintf(
                    'CREATE INDEX IF NOT EXISTS %s ON %s (%s)',
                    self::quote($name),
                    self::quote($table),
                    implode(', ', array_map(self::quote(...), $columns)),
                ),
                'kind' => 'btree',
            ];
        }

        return $statements;
    }

    /**
     * Целевые btree-индексы: имя (с плейсхолдером {table}) и колонки.
     *
     * @return list<array{0: non-empty-string, 1: list<non-empty-string>}>
     */
    private static function btreeIndexes(): array
    {
        return [
            ['{table}_event_id_index', ['event', 'id']],
            ['{table}_created_at_index', ['created_at']],
            ['{table}_log_name_id_index', ['log_name', 'id']],
        ];
    }

    /**
     * @param non-empty-string $table
     * @return list<array{0: non-empty-string, 1: list<non-empty-string>}>
     */
    private static function resolvedBtreeIndexes(string $table): array
    {
        $resolved = [];

        foreach (self::btreeIndexes() as [$name, $columns]) {
            $resolvedName = str_replace('{table}', $table, $name);
            $resolved[] = [$resolvedName, $columns];
        }

        return $resolved;
    }

    private static function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}
