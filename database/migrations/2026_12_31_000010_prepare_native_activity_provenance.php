<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use MoonShine\MoonTrail\Support\MoonTrailConfig;
use MoonShine\MoonTrail\Support\OwnedActivitySchema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $connection = DB::connection($this->getConnection());

        if (! $connection->getSchemaBuilder()->hasTable('moontrail_activity_log') && MoonTrailConfig::activityDriver() !== 'database') {
            return; // Old explicitly published native migration can be present in another mode.
        }
        OwnedActivitySchema::prepareNative($connection);
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a full compatible backup to downgrade activity preparation.');
    }
};
