<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use MoonShine\MoonTrail\Support\OwnedActivitySchema;
use MoonShine\MoonTrail\Versioning\IdentityWidening;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $connection = DB::connection($this->getConnection());
        OwnedActivitySchema::ensureCoreProvenance($connection);
        (new IdentityWidening)->migrate($connection);
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a full compatible backup to downgrade widened identity keys.');
    }
};
