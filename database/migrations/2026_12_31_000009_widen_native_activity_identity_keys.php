<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use MoonShine\MoonTrail\Versioning\IdentityWidening;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        (new IdentityWidening)->migrate(DB::connection($this->getConnection()), native: true);
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a full compatible backup to downgrade widened activity identity keys.');
    }
};
