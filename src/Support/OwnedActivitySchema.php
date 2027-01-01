<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Provenance\SpentActivityClaims;
use MoonShine\MoonTrail\Versioning\IdentityWidening;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;

final class OwnedActivitySchema
{
    public static function ensureCoreProvenance(Connection $connection): void
    {
        $schema = $connection->getSchemaBuilder();

        if (! $schema->hasColumn('model_versions', 'activity_provenance')) {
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
    }

    public static function prepareNative(Connection $connection): void
    {
        $model = new MoonTrailActivity;

        if ($model->getConnection() !== $connection || ! $connection->getSchemaBuilder()->hasTable($model->getTable())) {
            throw new RuntimeException('Native activity storage is unavailable on the selected connection.');
        }
        (new IdentityWidening)->migrate($connection, native: true);
        $schema = $connection->getSchemaBuilder();

        foreach ([['subject_type', 'subject_id'], ['model_type', 'model_id'], ['causer_type', 'causer_id'], ['event'], ['log_name'], ['created_at']] as $columns) {
            if (! $schema->hasIndex($model->getTable(), $columns)) {
                $schema->table($model->getTable(), static function (Blueprint $table) use ($columns): void {
                    $table->index($columns);
                });
            }
        }
        self::prepare($model);
        (new SpentActivityClaims)->preservePrepared($model);
    }

    /** Explicit owner action only. Never change host key columns, indexes except correlation, or another connection. */
    public static function prepareSpatie(Connection $connection): void
    {
        if (! class_exists(Activity::class) || config('activitylog.activity_model', Activity::class) !== Activity::class) {
            throw new RuntimeException('Stock Spatie activity model is required.');
        }
        $model = new Activity;

        if ($model->getConnection() !== $connection) {
            throw new RuntimeException('External activity connection differs from the selected connection.');
        }

        self::prepare($model);
        (new SpentActivityClaims)->preservePrepared($model);
    }

    public static function assertReady(Model $model): void
    {
        $columns = self::base($model);
        $schema = $model->getConnection()->getSchemaBuilder();

        foreach (['moontrail_correlation', 'moontrail_version_binding'] as $name) {
            if (! isset($columns[$name]) || ! self::proofColumn($columns[$name])) {
                throw new RuntimeException('Activity provenance preparation is incomplete.');
            }
        }

        if (! $schema->hasIndex($model->getTable(), ['moontrail_correlation'], 'unique')) {
            throw new RuntimeException('Activity provenance preparation is incomplete.');
        }
    }

    private static function prepare(Model $model): void
    {
        $columns = self::base($model);
        $schema = $model->getConnection()->getSchemaBuilder();
        $table = $model->getTable();

        // Validate existing partial columns before any new DDL.
        foreach (['moontrail_correlation', 'moontrail_version_binding'] as $name) {
            if (isset($columns[$name]) && ! self::proofColumn($columns[$name])) {
                throw new RuntimeException('Existing activity provenance schema is incompatible.');
            }
        }

        foreach (['moontrail_correlation', 'moontrail_version_binding'] as $name) {
            if (! isset($columns[$name])) {
                $schema->table($table, static function (Blueprint $blueprint) use ($name): void {
                    $blueprint->string($name, 64)->nullable();
                });
            }
        }

        if (! $schema->hasIndex($table, ['moontrail_correlation'], 'unique')) {
            $schema->table($table, static function (Blueprint $blueprint): void {
                $blueprint->unique('moontrail_correlation');
            });
        }
        self::assertReady($model);
    }

    /** @return array<string,array<string,mixed>> */
    private static function base(Model $model): array
    {
        $connection = $model->getConnection();
        $schema = $connection->getSchemaBuilder();
        $table = $model->getTable();

        if (! in_array($model::class, [MoonTrailActivity::class, Activity::class], true) || ! $schema->hasTable($table)) {
            throw new RuntimeException('Activity storage is not prepared; install the selected backend first.');
        }
        $columns = array_column($schema->getColumns($table), null, 'name');
        $required = ['id', 'subject_type', 'subject_id', 'causer_type', 'causer_id', 'log_name', 'event', 'properties', 'description', 'created_at'];

        if ($model instanceof MoonTrailActivity) {
            $required = [...$required, 'model_type', 'model_id'];
        }

        if (array_diff($required, array_keys($columns)) !== [] || ! IdentityStorage::numericStorageType($columns['id']['type'], $connection->getDriverName())
            || ! $columns['id']['auto_increment'] || ! $schema->hasIndex($table, ['id'], 'primary') || $model->getKeyType() !== 'int' || $model->getKeyName() !== 'id' || ! $model->getIncrementing()) {
            throw new RuntimeException('Activity storage requires a numeric primary record ID and stock schema.');
        }

        foreach (['subject_id', 'causer_id'] as $name) {
            if (! IdentityStorage::knownIdentityStorageType($columns[$name]['type'], $connection->getDriverName()) || ! $columns[$name]['nullable']) {
                throw new RuntimeException('Activity polymorphic key schema is incompatible.');
            }
        }

        foreach ([['subject_type', 'subject_id'], ['causer_type', 'causer_id']] as $identityIndex) {
            if (! $schema->hasIndex($table, $identityIndex)) {
                throw new RuntimeException('Activity polymorphic key index is missing.');
            }
        }

        return $columns;
    }

    /** @param array<string,mixed> $definition */
    private static function proofColumn(array $definition): bool
    {
        return $definition['nullable'] === true && in_array($definition['type'], ['varchar', 'varchar(64)', 'character varying(64)'], true);
    }
}
