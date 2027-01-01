<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use MoonShine\MoonTrail\Logging\DatabaseActivityLogger;
use MoonShine\MoonTrail\Logging\SpatieActivityLogger;
use MoonShine\MoonTrail\MoonTrailServiceProvider;
use MoonShine\MoonTrail\Support\ActivityRuntime;
use Orchestra\Testbench\TestCase;
use RuntimeException;
use Spatie\Activitylog\ActivitylogServiceProvider;

final class BackendMigrationSubject extends Model
{
    protected $table = 'migration_subjects';

    protected $fillable = ['name'];
}

final class BackendMigrationLifecycleTest extends TestCase
{
    private string $fixtureRoot;

    private string $driver = 'none';

    protected function setUp(): void
    {
        $this->fixtureRoot = sys_get_temp_dir() . '/moontrail-backend-' . bin2hex(random_bytes(6));
        (new Filesystem)->ensureDirectoryExists($this->fixtureRoot . '/database/migrations');
        (new Filesystem)->ensureDirectoryExists($this->fixtureRoot . '/config');
        touch($this->fixtureRoot . '/test.sqlite');
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem)->deleteDirectory($this->fixtureRoot);
    }

    public function test_fresh_no_activity_migration_and_late_native_restart(): void
    {
        // Real Artisan migrator uses only the package provider's registered paths.
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        self::assertTrue(Schema::hasColumns('model_versions', ['activity_provenance', 'activity_correlation', 'identity_digest']));
        self::assertFalse(Schema::hasTable('moontrail_activity_log'));
        self::assertFalse(Schema::hasTable('activity_log'));

        $this->artisan('vendor:publish', ['--tag' => 'moontrail-versions'])->assertSuccessful();
        self::assertTrue(File::exists(database_path('migrations/2026_12_31_000008_widen_version_identity_keys.php')));
        self::assertFalse(File::exists(database_path('migrations/2026_12_31_000007_add_activity_provenance.php')));
        self::assertFalse(File::exists(database_path('migrations/2024_01_01_000002_create_moontrail_activity_log_table.php')));
        $before = DB::table('migrations')->count();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        self::assertSame($before, DB::table('migrations')->count());

        $this->driver = 'database';
        $this->refreshApplication();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        self::assertTrue(Schema::hasColumns('moontrail_activity_log', ['subject_id', 'moontrail_correlation', 'moontrail_version_binding']));
        self::assertTrue(Schema::hasIndex('moontrail_activity_log', ['moontrail_correlation'], 'unique'));
        self::assertFalse(Schema::hasTable('activity_log'));
        self::assertFalse(DB::table('migrations')->where('migration', '2026_12_31_000007_add_activity_provenance')->exists());
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $subject = $this->subject();
        self::assertNotNull((new DatabaseActivityLogger)->log($subject, 'created'));
        $legacy = database_path('migrations/2026_12_31_000007_add_activity_provenance.php');
        File::put($legacy, '<?php // preserved host file, do not overwrite');
        $this->artisan('vendor:publish', ['--tag' => 'moontrail-versions', '--force' => true])->assertSuccessful();
        self::assertSame('<?php // preserved host file, do not overwrite', File::get($legacy));
    }

    public function test_external_spatie_table_is_not_changed_by_core_migrate_and_requires_explicit_preparation(): void
    {
        $this->driver = 'spatie';
        $this->refreshApplication();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->artisan('moontrail:prepare-activity', ['--logger' => 'spatie', '--database' => 'fixture', '--force' => true])->assertFailed();
        // An existing host stock activity schema is outside package auto migrations.
        Schema::create('activity_log', static function (Blueprint $table): void {
            $table->id();
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->nullableMorphs('subject');
            // Host migration is initially incomplete: no causer composite index.
            $table->string('causer_type')->nullable();
            $table->unsignedBigInteger('causer_id')->nullable();
            $table->string('event')->nullable();
            $table->uuid('batch_uuid')->nullable();
            $table->json('properties')->nullable();
            $table->timestamps();
        });
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        self::assertFalse(Schema::hasColumn('activity_log', 'moontrail_correlation'));
        self::assertFalse(Schema::hasTable('moontrail_activity_log'));
        $subject = $this->subject();

        try {
            (new SpatieActivityLogger)->log($subject, 'created');
            self::fail('Unprepared owned external logger wrote an activity.');
        } catch (RuntimeException) {
            self::assertSame(0, DB::table('activity_log')->count());
        }
        $this->artisan('moontrail:prepare-activity', ['--logger' => 'spatie', '--database' => 'fixture', '--force' => true])->assertFailed();
        self::assertFalse(Schema::hasColumn('activity_log', 'moontrail_correlation'));
        Schema::table('activity_log', static function (Blueprint $table): void {
            $table->index(['causer_type', 'causer_id']);
        });
        config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $this->artisan('moontrail:prepare-activity', ['--logger' => 'spatie', '--database' => 'other', '--force' => true])->assertFailed();
        self::assertFalse(Schema::hasColumn('activity_log', 'moontrail_correlation'));
        self::assertFalse(Schema::connection('other')->hasTable('activity_log'));
        $this->artisan('moontrail:prepare-activity', ['--logger' => 'spatie', '--database' => 'fixture', '--force' => true])->assertSuccessful();
        self::assertTrue(Schema::hasColumns('activity_log', ['moontrail_correlation', 'moontrail_version_binding']));
        self::assertTrue(Schema::hasIndex('activity_log', ['moontrail_correlation'], 'unique'));
        $this->artisan('moontrail:prepare-activity', ['--logger' => 'spatie', '--database' => 'fixture', '--force' => true])->assertSuccessful();
        self::assertNotNull((new SpatieActivityLogger)->log($subject, 'created'));
        $old = DB::table('activity_log')->first();
        // Real restart Spatie -> native -> auto; old external raw row remains byte-identical.
        $this->driver = 'database';
        $this->refreshApplication();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        self::assertSame('database', app(ActivityRuntime::class)->resolvedDriver);
        self::assertNotNull((new DatabaseActivityLogger)->log(BackendMigrationSubject::query()->firstOrFail(), 'created'));
        $this->driver = 'auto';
        $this->refreshApplication();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        self::assertSame('spatie', app(ActivityRuntime::class)->resolvedDriver);
        self::assertSame((array) $old, (array) DB::table('activity_log')->first());
    }

    protected function getPackageProviders($app): array
    {
        return [ActivitylogServiceProvider::class, MoonTrailServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app->useDatabasePath($this->fixtureRoot . '/database');
        $app->useConfigPath($this->fixtureRoot . '/config');
        $app['config']->set('database.default', 'fixture');
        $app['config']->set('database.connections.fixture', [
            'driver' => 'sqlite', 'database' => $this->fixtureRoot . '/test.sqlite', 'prefix' => '',
        ]);
        $app['config']->set('activitylog.database_connection', 'fixture');
        $app['config']->set('activitylog.table_name', 'activity_log');
        $app['config']->set('moontrail.activity_logger', $this->driver);
        $app['config']->set('moontrail.ui_adapter', 'headless');
    }

    private function subject(): BackendMigrationSubject
    {
        Schema::create('migration_subjects', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        return BackendMigrationSubject::query()->create(['name' => 'synthetic subject']);
    }
}
