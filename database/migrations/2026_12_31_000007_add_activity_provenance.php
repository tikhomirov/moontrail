<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use Spatie\Activitylog\Models\Activity;

return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection($this->getConnection());
        $schema = $connection->getSchemaBuilder();

        if (! $schema->hasColumn('model_versions', 'activity_provenance')) {
            // NULL is deliberately legacy_unverified; no inferred backfill from an activity ID or timestamp.
            $schema->table('model_versions', static function (Blueprint $table): void {
                $table->json('activity_provenance')->nullable();
            });
        }

        if (! $schema->hasColumn('model_versions', 'activity_correlation')) {
            $schema->table('model_versions', static function (Blueprint $table): void {
                $table->string('activity_correlation', 64)->nullable();
            });
        }

        if (! $schema->hasIndex('model_versions', ['activity_correlation'], 'unique')) {
            $schema->table('model_versions', static function (Blueprint $table): void {
                $table->unique('activity_correlation');
            });
        }
        $models = [new MoonTrailActivity];

        if (class_exists(Activity::class) && config('activitylog.activity_model', Activity::class) === Activity::class) {
            $models[] = new Activity;
        }

        foreach ($models as $model) {
            $table = $model->getTable();

            // Cross-store writers remain unverified; never mutate an unrelated database from this migration.
            if ($model->getConnection() !== $connection || ! $schema->hasTable($table)) {
                continue;
            }

            if (! $schema->hasColumn($table, 'moontrail_correlation')) {
                $schema->table($table, static function (Blueprint $blueprint): void {
                    $blueprint->string('moontrail_correlation', 64)->nullable();
                });
            }

            if (! $schema->hasColumn($table, 'moontrail_version_binding')) {
                $schema->table($table, static function (Blueprint $blueprint): void {
                    $blueprint->string('moontrail_version_binding', 64)->nullable();
                });
            }

            if (! $schema->hasIndex($table, ['moontrail_correlation'], 'unique')) {
                $schema->table($table, static function (Blueprint $blueprint): void {
                    $blueprint->unique('moontrail_correlation');
                });
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a full compatible backup to downgrade activity provenance.');
    }
};
