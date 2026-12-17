<?php

declare(strict_types=1);

use MoonShine\MoonTrail\Support\ActivityIndexStatements;

it('builds concurrent btree and trigram statements for pgsql', function (): void {
    $statements = ActivityIndexStatements::forDriver('pgsql', 'activity_log');

    $kinds = array_column($statements, 'kind');

    expect($statements)->toHaveCount(8) // 1 extension + 3 btree + 4 gin
        ->and($kinds)->toContain('extension')->toContain('btree')->toContain('gin');

    $first = $statements[0];
    expect($first['name'])->toBe('pg_trgm')
        ->and($first['sql'])->toBe('CREATE EXTENSION IF NOT EXISTS pg_trgm');

    $btree = array_values(array_filter($statements, static fn (array $s): bool => $s['kind'] === 'btree'));

    expect($btree[0]['name'])->toBe('activity_log_event_id_index')
        ->and($btree[0]['sql'])->toContain('CREATE INDEX CONCURRENTLY IF NOT EXISTS "activity_log_event_id_index" ON "activity_log" ("event", "id")')
        ->and($btree[1]['sql'])->toContain('("created_at")')
        ->and($btree[2]['name'])->toBe('activity_log_log_name_id_index');

    $gin = array_values(array_filter($statements, static fn (array $s): bool => $s['kind'] === 'gin'));

    expect($gin)->toHaveCount(4)
        ->and($gin[0]['sql'])->toContain('USING gin (("description") gin_trgm_ops)')
        ->and($gin[1]['name'])->toBe('activity_log_event_trgm_idx')
        ->and($gin[2]['name'])->toBe('activity_log_subject_type_trgm_idx')
        ->and($gin[3]['name'])->toBe('activity_log_log_name_trgm_idx');
});

it('builds plain btree indexes only for sqlite', function (): void {
    $statements = ActivityIndexStatements::forDriver('sqlite', 'moontrail_activity_log');

    $kinds = array_column($statements, 'kind');

    expect($statements)->toHaveCount(3)
        ->and($kinds)->each->toBe('btree');

    foreach ($statements as $statement) {
        expect($statement['sql'])
            ->toContain('CREATE INDEX IF NOT EXISTS')
            ->not->toContain('CONCURRENTLY')
            ->not->toContain('gin_trgm_ops');
    }
});

it('does not touch other drivers', function (): void {
    expect(ActivityIndexStatements::forDriver('mysql', 'activity_log'))->toBe([])
        ->and(ActivityIndexStatements::forDriver('unknown', 'activity_log'))->toBe([]);
});

it('escapes table names with quotes', function (): void {
    $statements = ActivityIndexStatements::forDriver('pgsql', 'weird"table');

    $btree = array_values(array_filter($statements, static fn (array $s): bool => $s['kind'] === 'btree'));

    expect($btree[0]['sql'])->toContain('ON "weird""table"');
});
