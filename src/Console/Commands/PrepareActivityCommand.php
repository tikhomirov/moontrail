<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\DB;
use MoonShine\MoonTrail\Support\OwnedActivitySchema;
use Throwable;

final class PrepareActivityCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'moontrail:prepare-activity {--logger= : database or spatie} {--database= : actual activity connection} {--force : Apply during a verified frozen maintenance window}';

    protected $description = 'Explicitly prepare activity provenance on an already installed backend; never widen external keys';

    public function handle(): int
    {
        $logger = $this->option('logger');
        $database = $this->option('database');

        if (! in_array($logger, ['database', 'spatie'], true) || ($database !== null && (! is_string($database) || $database === ''))) {
            $this->error('Specify database or spatie and the actual activity connection.');

            return self::FAILURE;
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        try {
            $connection = DB::connection($database);

            if ($logger === 'spatie') {
                OwnedActivitySchema::prepareSpatie($connection);
            } else {
                OwnedActivitySchema::prepareNative($connection);
            }
        } catch (Throwable) {
            $this->error('Activity preparation failed. Check the actual connection, stock table, key schema and indexes; run backend migrations first.');

            return self::FAILURE;
        }
        $this->info('Activity provenance schema verified and ready. Restart application workers before changing effective driver.');

        return self::SUCCESS;
    }
}
