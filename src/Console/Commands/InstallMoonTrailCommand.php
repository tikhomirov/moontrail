<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Console\Commands;

use Illuminate\Console\Command;
use Livewire\Livewire;
use MoonShine\MoonTrail\Support\MigrationPaths;
use MoonShine\MoonTrail\Support\MoonShineUiSupport;
use Spatie\Activitylog\Models\Activity;

final class InstallMoonTrailCommand extends Command
{
    protected $signature = 'moontrail:install {--ui= : moonshine, livewire, headless} {--logger= : spatie, database, none}';

    protected $description = 'Publish MoonTrail configuration and migrations without modifying application code';

    public function handle(): int
    {
        $ui = $this->option('ui') ?: ($this->input->isInteractive() ? $this->choice('UI', ['headless', 'moonshine', 'livewire'], 'headless') : 'headless');
        $logger = $this->option('logger') ?: ($this->input->isInteractive() ? $this->choice('Activity logger', ['spatie', 'database', 'none'], 'none') : 'none');

        if (! in_array($ui, ['headless', 'moonshine', 'livewire'], true) || ! in_array($logger, ['spatie', 'database', 'none'], true)) {
            $this->error('Unsupported MoonTrail UI or logger.');

            return self::FAILURE;
        }

        if ($ui === 'moonshine' && ! app(MoonShineUiSupport::class)->available()) {
            $this->error(MoonShineUiSupport::REQUIREMENT_MESSAGE);

            return self::FAILURE;
        }

        if ($ui === 'livewire' && ! class_exists(Livewire::class)) {
            $this->error('Install livewire/livewire before choosing Livewire UI.');

            return self::FAILURE;
        }

        if ($logger === 'spatie' && ! class_exists(Activity::class)) {
            $this->error('Install spatie/laravel-activitylog before choosing Spatie logging.');

            return self::FAILURE;
        }

        $configPath = config_path('moontrail.php');

        if (file_exists($configPath)) {
            $this->warn('Existing config/moontrail.php was not overwritten. Set ui_adapter and activity_logger manually.');
        } else {
            $config = file_get_contents(__DIR__ . '/../../../config/moontrail.php');

            if ($config === false) {
                $this->error('Could not read MoonTrail configuration template.');

                return self::FAILURE;
            }
            $config = str_replace("'ui_adapter' => 'headless'", "'ui_adapter' => '{$ui}'", $config);
            $config = str_replace("env('MOONTRAIL_LOGGER', 'auto')", "env('MOONTRAIL_LOGGER', '{$logger}')", $config);
            file_put_contents($configPath, $config);
            $this->info('Published config/moontrail.php.');
        }

        $migrations = $logger === 'database' ? [...MigrationPaths::core(), ...MigrationPaths::native()] : MigrationPaths::core();

        foreach ($migrations as $migration) {
            $destination = database_path('migrations/' . $migration);

            if (! file_exists($destination)) {
                copy(MigrationPaths::path($migration), $destination);
                $this->info("Published {$migration}.");
            }
        }

        $this->components->info('No migrations were run and no application code was changed.');
        $this->line('Next: configure the model policy, add HasMoonTrail to selected models, embed the selected UI, then run migrations in a safe deployment step.');

        if ($logger === 'spatie') {
            $this->line('Install and migrate the stock Spatie activity table, then run moontrail:prepare-activity --logger=spatie on its actual connection before logging.');
        }

        return self::SUCCESS;
    }
}
