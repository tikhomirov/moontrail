<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

it('reports check output without changing the schema', function (): void {
    $before = collect(Schema::getIndexes('activity_log'))->pluck('name')->all();

    $this->artisan('moontrail:optimize-activity-indexes', ['--check' => true])
        ->expectsOutputToContain('Activity table: activity_log')
        ->expectsOutputToContain('Missing: activity_log_event_id_index')
        ->assertSuccessful();

    $after = collect(Schema::getIndexes('activity_log'))->pluck('name')->all();

    expect($after)->toBe($before);
});

it('creates indexes on sqlite idempotently', function (): void {
    $this->artisan('moontrail:optimize-activity-indexes')->assertSuccessful();

    $names = collect(Schema::getIndexes('activity_log'))->pluck('name')->all();

    expect($names)
        ->toContain('activity_log_event_id_index')
        ->toContain('activity_log_created_at_index')
        ->toContain('activity_log_log_name_id_index');

    // Повторный запуск не падает: индексы уже существуют.
    $this->artisan('moontrail:optimize-activity-indexes')
        ->expectsOutputToContain('Already exists: activity_log_event_id_index')
        ->assertSuccessful();
});
