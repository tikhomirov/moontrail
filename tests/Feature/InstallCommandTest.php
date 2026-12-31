<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use MoonShine\MoonTrail\Support\MoonShineUiSupport;

beforeEach(function (): void {
    $root = sys_get_temp_dir() . '/moontrail-install-' . uniqid();
    $this->app->useConfigPath($root . '/config');
    $this->app->useDatabasePath($root . '/database');
    File::ensureDirectoryExists(config_path());
    File::ensureDirectoryExists(database_path('migrations'));
});

afterEach(function (): void {
    File::deleteDirectory(dirname(config_path()));
});

it('publishes configuration and only version migrations for spatie', function (): void {
    $this->artisan('moontrail:install', ['--no-interaction' => true, '--ui' => 'headless', '--logger' => 'spatie'])
        ->assertExitCode(0);

    expect(File::exists(config_path('moontrail.php')))->toBeTrue()
        ->and(File::exists(database_path('migrations/2024_01_01_000001_create_model_versions_table.php')))->toBeTrue()
        ->and(File::exists(database_path('migrations/2026_12_31_000006_create_rollback_consumptions.php')))->toBeTrue()
        ->and(File::exists(database_path('migrations/2026_12_31_000008_widen_version_identity_keys.php')))->toBeTrue()
        ->and(File::exists(database_path('migrations/2026_12_31_000007_add_activity_provenance.php')))->toBeFalse()
        ->and(File::exists(database_path('migrations/2024_01_01_000002_create_moontrail_activity_log_table.php')))->toBeFalse()
        ->and(File::get(config_path('moontrail.php')))->toContain("'ui_adapter' => 'headless'");
});

it('does not overwrite existing configuration when run again', function (): void {
    $this->artisan('moontrail:install', ['--no-interaction' => true, '--ui' => 'headless', '--logger' => 'none'])
        ->assertExitCode(0);

    File::put(config_path('moontrail.php'), '<?php return ["custom" => true];');

    $this->artisan('moontrail:install', ['--no-interaction' => true, '--ui' => 'headless', '--logger' => 'spatie'])
        ->assertExitCode(0);

    expect(File::get(config_path('moontrail.php')))->toBe('<?php return ["custom" => true];');
});

it('rejects unsupported adapters before publishing files', function (): void {
    $before = File::exists(config_path('moontrail.php')) ? File::get(config_path('moontrail.php')) : null;

    $this->artisan('moontrail:install', ['--no-interaction' => true, '--ui' => 'unknown'])
        ->assertExitCode(1);

    expect(File::exists(config_path('moontrail.php')) ? File::get(config_path('moontrail.php')) : null)->toBe($before);
});

it('rejects installing unsupported MoonShine UI before publishing anything', function (): void {
    app()->instance(MoonShineUiSupport::class, new MoonShineUiSupport(static fn (): string => '4.8.0.0'));
    $this->artisan('moontrail:install', ['--no-interaction' => true, '--ui' => 'moonshine', '--logger' => 'database'])
        ->expectsOutputToContain('^4.18.2 or ^5.0')
        ->assertExitCode(1);
    expect(File::exists(config_path('moontrail.php')))->toBeFalse()
        ->and(File::files(database_path('migrations')))->toBe([]);
});
