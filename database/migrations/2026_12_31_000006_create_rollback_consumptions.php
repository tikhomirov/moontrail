<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        if ($schema->hasTable('moontrail_rollback_consumptions')) {
            if (! $schema->hasColumns('moontrail_rollback_consumptions', ['nonce_digest', 'expires_at']) || ! $schema->hasIndex('moontrail_rollback_consumptions', ['nonce_digest'], 'primary')) {
                throw new RuntimeException('Rollback confirmation receipt schema is incompatible.');
            }

            return;
        }
        $schema->create('moontrail_rollback_consumptions', static function (Blueprint $table): void {
            $table->string('nonce_digest', 64)->primary();
            $table->unsignedBigInteger('expires_at')->index();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a full compatible backup to downgrade rollback confirmations.');
    }
};
