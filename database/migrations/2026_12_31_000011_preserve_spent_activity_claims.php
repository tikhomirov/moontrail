<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use MoonShine\MoonTrail\Provenance\SpentActivityClaims;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        (new SpentActivityClaims)->install(DB::connection($this->getConnection()));
    }

    public function down(): void
    {
        throw new RuntimeException('Spent activity claims must be retained. Restore a compatible full backup to downgrade.');
    }
};
