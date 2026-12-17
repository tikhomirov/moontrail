<?php

declare(strict_types=1);

use MoonShine\MoonTrail\Resources\MoonTrailResource;
use MoonShine\MoonTrail\Support\MoonTrailConfig;

it('keeps only non-empty strings from isolated log names', function (): void {
    config()->set('moontrail.isolated_log_names', ['secrets', '', 12, 'audit']);

    expect(MoonTrailConfig::isolatedLogNames())->toBe(['secrets', 'audit']);

    config()->set('moontrail.isolated_log_names', 'secrets');

    expect(MoonTrailConfig::isolatedLogNames())->toBe([]);
});

it('reads the documented activity logger driver', function (): void {
    config()->set('moontrail.activity_logger', 'database');

    expect(MoonTrailConfig::activityDriver())->toBe('database');
});

it('reads versioning settings from documented keys', function (): void {
    config()->set('moontrail.versioning.enabled', false);
    config()->set('moontrail.versioning.max_versions', 10);
    config()->set('moontrail.versioning.overflow_strategy', 'prevent');

    expect(MoonTrailConfig::versioningEnabled())->toBeFalse()
        ->and(MoonTrailConfig::versionLimit())->toBe(10)
        ->and(MoonTrailConfig::versionOnLimit())->toBe('prevent');
});

it('reads auto-tracking models from auto_track_models', function (): void {
    config()->set('moontrail.auto_track_models', [\MoonShine\Laravel\Models\MoonshineUser::class]);

    expect(MoonTrailConfig::autoTrackModels())->toBe([\MoonShine\Laravel\Models\MoonshineUser::class]);
});

it('reads menu models from tracked_models', function (): void {
    config()->set('moontrail.tracked_models', [\MoonShine\Laravel\Models\MoonshineUser::class]);

    expect(MoonTrailConfig::menuModels())->toBe([\MoonShine\Laravel\Models\MoonshineUser::class]);
});

it('reads resource registration from resource.in_menu', function (): void {
    config()->set('moontrail.resource.in_menu', true);
    config()->set('moontrail.resource.class', MoonTrailResource::class);

    expect(MoonTrailConfig::resourceRegister())->toBeTrue()
        ->and(MoonTrailConfig::resourceClass())->toBe(MoonTrailResource::class);
});

it('maps rollback booleans to validation strategy', function (): void {
    config()->set('moontrail.rollback.validate', false);
    config()->set('moontrail.rollback.require_rules', false);

    expect(MoonTrailConfig::rollbackValidation())->toBe('none');

    config()->set('moontrail.rollback.validate', true);
    config()->set('moontrail.rollback.require_rules', false);

    expect(MoonTrailConfig::rollbackValidation())->toBe('if_rules_provided');

    config()->set('moontrail.rollback.validate', true);
    config()->set('moontrail.rollback.require_rules', true);

    expect(MoonTrailConfig::rollbackValidation())->toBe('required');
});

it('reads filter options from documented keys', function (): void {
    config()->set('moontrail.filter_options.strategy', 'static');
    config()->set('moontrail.filter_options.cache.enabled', true);
    config()->set('moontrail.filter_options.cache.ttl', 120);

    expect(MoonTrailConfig::filterSource())->toBe('static')
        ->and(MoonTrailConfig::filterCacheEnabled())->toBeTrue()
        ->and(MoonTrailConfig::filterCacheTtl())->toBe(120);
});

it('reads performance keys for caches, search and timeouts', function (): void {
    config()->set('moontrail.ui.stats_cache.enabled', false);
    config()->set('moontrail.ui.stats_cache.fresh_ttl', 11);
    config()->set('moontrail.ui.stats_cache.stale_ttl', 12);
    config()->set('moontrail.ui.count_cache.enabled', false);
    config()->set('moontrail.ui.count_cache.fresh_ttl', 13);
    config()->set('moontrail.ui.count_cache.stale_ttl', 14);
    config()->set('moontrail.ui.search_in_json', true);
    config()->set('moontrail.ui.searchable_filters', false);
    config()->set('moontrail.ui.statement_timeout', 45);

    expect(MoonTrailConfig::statsCacheEnabled())->toBeFalse()
        ->and(MoonTrailConfig::statsCacheFreshTtl())->toBe(11)
        ->and(MoonTrailConfig::statsCacheStaleTtl())->toBe(12)
        ->and(MoonTrailConfig::countCacheEnabled())->toBeFalse()
        ->and(MoonTrailConfig::countCacheFreshTtl())->toBe(13)
        ->and(MoonTrailConfig::countCacheStaleTtl())->toBe(14)
        ->and(MoonTrailConfig::searchInJson())->toBeTrue()
        ->and(MoonTrailConfig::searchableFilters())->toBeFalse()
        ->and(MoonTrailConfig::statementTimeoutSeconds())->toBe(45);
});

it('falls back to defaults for malformed performance values', function (): void {
    config()->set('moontrail.ui.stats_cache.fresh_ttl', 'soon');
    config()->set('moontrail.ui.count_cache.stale_ttl', []);
    config()->set('moontrail.ui.statement_timeout', 'never');

    expect(MoonTrailConfig::statsCacheFreshTtl())->toBe(300)
        ->and(MoonTrailConfig::countCacheStaleTtl())->toBe(21600)
        ->and(MoonTrailConfig::statementTimeoutSeconds())->toBe(30);
});

it('keeps zero statement timeout as a valid off value', function (): void {
    config()->set('moontrail.ui.statement_timeout', 0);

    expect(MoonTrailConfig::statementTimeoutSeconds())->toBe(0);
});

it('uses a long default ttl for distinct filter values cache', function (): void {
    config()->set('moontrail.filter_options.cache.ttl', 'soon');

    expect(MoonTrailConfig::filterCacheTtl())->toBe(3600);
});

it('falls back to ui keys for performance warnings', function (): void {
    config()->set('moontrail.filter_options.warn_on_expensive_distinct_values');
    config()->set('moontrail.ui.warn_on_expensive_distinct_values', false);

    expect(MoonTrailConfig::filterWarnOnExpensiveQueries())->toBeFalse();

    config()->set('moontrail.filter_options.distinct_values_warn_threshold');
    config()->set('moontrail.ui.distinct_values_warn_threshold', 12345);

    expect(MoonTrailConfig::filterWarnThreshold())->toBe(12345);
});
