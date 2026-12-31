<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use MoonShine\MoonTrail\Versioning\VersionLedgerMigrator;
use MoonShine\MoonTrail\Versioning\VersionStore;

return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection($this->getConnection());
        $schema = Schema::connection($connection->getName());

        if (! $schema->hasTable('moontrail_version_store')) {
            $schema->create('moontrail_version_store', static function (Blueprint $table): void {
                $table->unsignedTinyInteger('id')->primary();
                $table->string('store_uuid', 36)->unique();
                $table->string('origin_digest', 64);
                $table->string('epoch', 36);
                $table->boolean('ready')->default(false);
            });
        }

        if (! $schema->hasTable('moontrail_version_ledger')) {
            $schema->create('moontrail_version_ledger', static function (Blueprint $table): void {
                $table->string('identity_digest', 64)->primary();
                $table->string('subject_type');
                $table->string('subject_key', 64);
                $table->string('subject_class')->nullable();
                $table->string('subject_table')->nullable();
                $table->string('subject_anchor', 64)->nullable();
                $table->string('generation', 36);
                $table->unsignedInteger('high_water');
                $table->boolean('retired')->default(false);
            });
        }

        if (! $schema->hasColumn('moontrail_version_ledger', 'subject_anchor')) {
            $schema->table('moontrail_version_ledger', static function (Blueprint $table): void {
                $table->string('subject_anchor', 64)->nullable();
            });
        }

        if (! $schema->hasIndex('moontrail_version_ledger', 'moontrail_subject_class_key_index')) {
            $schema->table('moontrail_version_ledger', static function (Blueprint $table): void {
                $table->index(['subject_class', 'subject_key'], 'moontrail_subject_class_key_index');
            });
        }

        if (! $schema->hasColumn('model_versions', 'identity_digest')) {
            $schema->table('model_versions', static function (Blueprint $table): void {
                $table->string('identity_digest', 64)->nullable();
            });
        }

        if (! $schema->hasColumn('model_versions', 'identity_generation')) {
            $schema->table('model_versions', static function (Blueprint $table): void {
                $table->string('identity_generation', 36)->nullable();
            });
        }

        if (! $schema->hasIndex('model_versions', 'moontrail_identity_version_unique')) {
            $schema->table('model_versions', static function (Blueprint $table): void {
                $table->unique(['identity_digest', 'version'], 'moontrail_identity_version_unique');
            });
        }
        $connection->table('moontrail_version_store')->insertOrIgnore([
            'id'    => 1, 'store_uuid' => (string) Str::uuid(), 'origin_digest' => VersionStore::origin($connection),
            'epoch' => (string) Str::uuid(), 'ready' => false,
        ]);
        (new VersionLedgerMigrator)->backfill($connection);

        // Old collations cannot implement canonical identity. Keep the original data/index
        // until all rows have their digest and the new unique constraint is installed.
        if ($schema->hasIndex('model_versions', 'model_versions_versionable_type_versionable_id_version_unique')) {
            $schema->table('model_versions', static function (Blueprint $table): void {
                $table->dropUnique('model_versions_versionable_type_versionable_id_version_unique');
            });
        }
        $connection->table('moontrail_version_store')->where('id', 1)->update(['ready' => true]);

    }

    public function down(): void
    {
        throw new RuntimeException('Restore a full compatible backup to downgrade the version ledger.');
    }
};
