<?php

declare(strict_types=1);

use Illuminate\Auth\Access\Gate;
use Illuminate\Auth\AuthManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use MoonShine\MoonTrail\Console\Commands\PruneMoonTrailCommand;
use MoonShine\MoonTrail\Contracts\RollbackStrategyContract;
use MoonShine\MoonTrail\Contracts\VersionManagerContract;
use MoonShine\MoonTrail\Events\ActivityLogged;
use MoonShine\MoonTrail\Events\ModelRolledBack;
use MoonShine\MoonTrail\Events\VersionCreated;
use MoonShine\MoonTrail\Exceptions\RollbackConflictException;
use MoonShine\MoonTrail\Exceptions\VersionLimitExceededException;
use MoonShine\MoonTrail\Logging\DatabaseActivityLogger;
use MoonShine\MoonTrail\Logging\ProtectedSpatieLogger;
use MoonShine\MoonTrail\Logging\SpatieActivityLogger;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\MoonTrailObserver;
use MoonShine\MoonTrail\Provenance\ActivityProvenance;
use MoonShine\MoonTrail\Provenance\ActivityWriteResult;
use MoonShine\MoonTrail\Support\ActivityModelResolver;
use MoonShine\MoonTrail\Support\ActivityRuntime;
use MoonShine\MoonTrail\Support\MoonTrailLogger;
use MoonShine\MoonTrail\Support\OwnedActivitySchema;
use MoonShine\MoonTrail\Support\SpatiePrivacyBoundary;
use MoonShine\MoonTrail\Traits\HasMoonTrailVersioning;
use MoonShine\MoonTrail\Versioning\ConfirmedRollback;
use MoonShine\MoonTrail\Versioning\IdentityWidening;
use MoonShine\MoonTrail\Versioning\RollbackService;
use MoonShine\MoonTrail\Versioning\VersionManager;
use MoonShine\MoonTrail\Versioning\VersionStore;
use Psr\Log\NullLogger;
use Spatie\Activitylog\ActivityLogStatus;
use Spatie\Activitylog\CauserResolver;
use Spatie\Activitylog\LogBatch;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\PendingActivityLog;

require __DIR__ . '/../../vendor/autoload.php';

// Derive real package migrations from the class actually autoloaded. The
// installed distribution never reads source-checkout migration copies.
function packageMigration(string $file): string
{
    $source = (new ReflectionClass(ModelVersion::class))->getFileName();

    if (! is_string($source)) {
        throw new RuntimeException('Cannot locate actual loaded MoonTrail package.');
    }

    return dirname($source, 3) . '/database/migrations/' . $file;
}

final class LedgerProbeSubject extends Model
{
    protected $table = 'probe_subjects';

    protected $fillable = ['name'];
}

final class ProvenanceProbeSubject extends Model
{
    protected $table = 'probe_subjects';

    protected $fillable = ['name', 'payload', 'amount', 'ratio', 'enabled'];

    protected $casts = ['payload' => 'array', 'amount' => 'decimal:2', 'ratio' => 'float', 'enabled' => 'boolean'];

    public function versions(): MorphMany
    {
        return $this->morphMany(ModelVersion::class, 'versionable');
    }
}

final class MixedProbeSubject extends Model
{
    public $incrementing = false;

    protected $table = 'probe_mixed_subjects';

    protected $fillable = ['id', 'name'];

    protected $keyType = 'string';
}

final class RelationProbeSubject extends Model
{
    use HasMoonTrailVersioning;

    public $incrementing = false;

    protected $table = 'probe_mixed_subjects';

    protected $fillable = ['id', 'name'];

    protected $keyType = 'string';

    // This physical Capsule fixture appends through the real VersionManager
    // explicitly, independently of application observer registration.
    protected static function bootHasMoonTrailVersioning(): void {}

    protected function initializeHasMoonTrailVersioning(): void {}
}

final class LedgerProbePolicy
{
    public function view(Model $actor, Model $subject): bool
    {
        return true;
    }

    public function rollback(Model $actor, Model $subject): bool
    {
        return true;
    }
}

$container = new Container;
Container::setInstance($container);
Facade::setFacadeApplication($container);
$container->instance('config', new Repository);
$capsule = new Manager($container);
$driver = getenv('PROBE_DRIVER') ?: 'sqlite';
$config = $driver === 'sqlite'
    ? ['driver' => 'sqlite', 'database' => '/tmp/probe.sqlite', 'busy_timeout' => 30000]
    : ['driver' => $driver, 'host' => 'probe-db', 'port' => $driver === 'mysql' ? 3306 : 5432, 'database' => 'probe', 'username' => 'probe', 'password' => 'synthetic-probe-password', 'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8', 'prefix' => ''];
$capsule->addConnection($config);
$dispatcher = new Dispatcher($container);
$capsule->setEventDispatcher($dispatcher);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$container->instance('db', $capsule->getDatabaseManager());
$container->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
$container->instance('events', $dispatcher);
$container->instance('log', new NullLogger);
$container['config']->set('moontrail', ['versioning' => ['max_versions' => 1, 'overflow_strategy' => 'delete_oldest'], 'ui' => ['hidden_fields' => [], 'masked_fields' => []], 'sensitive_hide' => []]);
$db = $capsule->getConnection();
$db->setTransactionManager(new DatabaseTransactionsManager);
$container['config']->set('activitylog', ['enabled' => true, 'default_auth_driver' => null, 'default_log_name' => 'default', 'activity_model' => Activity::class, 'table_name' => 'activity_log', 'database_connection' => $db->getName()]);
$manager = new VersionManager(new ActivityModelResolver(new ActivityRuntime('none', 'none', MoonTrailActivity::class, false, false)), new MoonTrailLogger);
$mode = $argv[1] ?? '';

if (in_array($mode, ['init', 'init-legacy', 'init-reset', 'init-uuid', 'init-ulid'], true)) {
    $freshMorph = in_array($mode, ['init-uuid', 'init-ulid'], true);

    if ($freshMorph) {
        Builder::defaultMorphKeyType($mode === 'init-uuid' ? 'uuid' : 'ulid');
    }

    if ($mode !== 'init') {
        foreach (['moontrail_activity_claims', 'moontrail_activity_codec_attestations', 'moontrail_identity_upgrades', 'activity_log', 'moontrail_activity_log', 'moontrail_rollback_consumptions', 'model_versions', 'moontrail_version_ledger', 'moontrail_version_store', 'probe_mixed_subjects', 'probe_subjects'] as $table) {
            $db->getSchemaBuilder()->dropIfExists($table);
        }
    }
    $db->getSchemaBuilder()->create('probe_subjects', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->jsonb('payload')->nullable();
        $table->decimal('amount', 12, 2)->nullable();
        $table->double('ratio')->nullable();
        $table->boolean('enabled')->nullable();
        $table->timestamps();
    });
    (require packageMigration('2024_01_01_000001_create_model_versions_table.php'))->up();
    LedgerProbeSubject::query()->create(['name' => 'synthetic']);

    if ($mode === 'init-legacy') {
        foreach ([1, 3] as $n) {
            $db->table('model_versions')->insert(['versionable_type' => LedgerProbeSubject::class, 'versionable_id' => 1, 'version' => $n, 'snapshot' => json_encode(['name' => 'legacy']), 'event' => 'created', 'activity_id' => 1]);
        }
        // Simulate interrupted nontransactional DDL: only first new column exists.
        $db->getSchemaBuilder()->table('model_versions', static function (Blueprint $table): void {
            $table->string('identity_digest', 64)->nullable();
        });
        $container['config']->set('moontrail.versioning.legacy_subjects', [LedgerProbeSubject::class => ['class' => LedgerProbeSubject::class, 'table' => 'probe_subjects']]);
    }
    (require packageMigration('2026_12_31_000005_create_version_ledger.php'))->up();
    (require packageMigration('2026_12_31_000006_create_rollback_consumptions.php'))->up();
    (require packageMigration('2024_01_01_000002_create_moontrail_activity_log_table.php'))->up();

    if ($freshMorph) {
        // Canonical fresh 1.4 core/native paths, not the historical combined 000007 migration.
        (require packageMigration('2026_12_31_000008_widen_version_identity_keys.php'))->up();
        (require packageMigration('2026_12_31_000009_widen_native_activity_identity_keys.php'))->up();
        (require packageMigration('2026_12_31_000010_prepare_native_activity_provenance.php'))->up();
        (require packageMigration('2026_12_31_000011_preserve_spent_activity_claims.php'))->up();

        try {
            OwnedActivitySchema::prepareSpatie($db);

            throw new LogicException('Missing external activity table preparation succeeded.');
        } catch (RuntimeException) {
            // Host stock table must actually exist.
        }
        (require __DIR__ . '/../database/migrations/2024_01_01_000000_create_activity_log_table.php')->up();

        if ($db->getSchemaBuilder()->hasColumn('activity_log', 'moontrail_correlation')) {
            throw new RuntimeException('Fresh core migration silently prepared external storage.');
        }
        OwnedActivitySchema::prepareSpatie($db);
        OwnedActivitySchema::prepareSpatie($db);
        echo "PASS {$driver}: fresh {$mode} morph default, native preparation and explicit late stock Spatie preparation.", PHP_EOL;
    } else {
        (require __DIR__ . '/../database/migrations/2024_01_01_000000_create_activity_log_table.php')->up();
        (require packageMigration('2026_12_31_000007_add_activity_provenance.php'))->up();
    }

    if ($mode === 'init-legacy' && $db->table('model_versions')->where('activity_id', 1)->whereNull('activity_provenance')->count() !== 2) {
        throw new RuntimeException('Legacy IDs were inferred or lost.');
    }
    exit;
}

if ($mode === 'manifest') {
    echo json_encode((new VersionStore)->restoreManifest($db), JSON_THROW_ON_ERROR);
    exit;
}

if ($mode === 'restore-epoch') {
    $manifest = json_decode(file_get_contents('/tmp/probe-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    $store = new VersionStore;
    $epoch = $store->rotateRestoredEpoch($db, $manifest);

    if ($epoch === $manifest['epoch'] || $store->restoreManifest($db)['store_uuid'] !== $manifest['store_uuid']) {
        throw new RuntimeException('Restore identity/epoch invalid.');
    }
    echo "PASS {$driver}: verified frozen backup epoch rotated, UUID preserved.",PHP_EOL;
    exit;
}
$subject = LedgerProbeSubject::query()->findOrFail(1);

if ($mode === 'widen-legacy') {
    $container['config']->set('moontrail.activity_logger', 'database');
    $container['config']->set('moontrail.versioning.max_versions', 0);
    $model = ProvenanceProbeSubject::query()->findOrFail(1);
    $versions = $model->versions()->orderBy('version')->get();
    $native = $versions->firstOrFail();

    if (! $native->activity instanceof MoonTrailActivity) {
        throw new RuntimeException('Pre-upgrade activity was not verified.');
    }
    $spatie = $versions->first(static fn (ModelVersion $v): bool => $v->getAttribute('activity_provenance')['driver'] === 'spatie');
    $proof = $native->getRawOriginal('activity_provenance');
    $claim = $native->activity->getRawOriginal('moontrail_version_binding');

    // Actual old native row with non-null numeric causer, then stale pre-upgrade proof.
    $logger = new DatabaseActivityLogger;
    $result = $logger->write($model, 'updated', ['causer' => $model]);
    $valid = $manager->recordObservedVersion($model, 'updated', $result)->fresh();
    $staleResult = $logger->write($model, 'updated', ['causer' => $model]);
    $stale = $manager->recordObservedVersion($model, 'updated', $staleResult)->fresh();
    $db->table('moontrail_activity_log')->where('id', $stale->activity_id)->update(['description' => 'changed before upgrade']);
    // Historical package activity retention removed a recorded row while the version survived.
    $missingNative = $manager->recordObservedVersion($model, 'updated', $logger->write($model, 'updated', ['causer' => $model]))->fresh();
    $nativeRaw = MoonTrailActivity::query()->findOrFail($missingNative->activity_id)->getRawOriginal();
    MoonTrailActivity::query()->whereKey($missingNative->activity_id)->delete();
    $status = new ActivityLogStatus($container['config']);
    $causer = new CauserResolver($container['config'], new AuthManager($container));
    $causer->resolveUsing(static fn (): null => null);
    $container->bind(PendingActivityLog::class, static function () use ($container, $status, $causer): PendingActivityLog {
        return new PendingActivityLog(new ProtectedSpatieLogger($container['config'], $status, new LogBatch, $causer), $status);
    });
    Activity::creating(SpatiePrivacyBoundary::sanitize(...));
    $spatieLogger = new SpatieActivityLogger;
    $missingSpatie = $manager->recordObservedVersion($model, 'updated', $spatieLogger->write($model, 'updated', ['causer' => $model]))->fresh();
    $spatieRaw = Activity::query()->findOrFail($missingSpatie->activity_id)->getRawOriginal();
    Activity::query()->whereKey($missingSpatie->activity_id)->delete();
    $alteredSpatie = $manager->recordObservedVersion($model, 'updated', $spatieLogger->write($model, 'updated', ['causer' => $model]))->fresh();
    $db->table('activity_log')->where('id', $alteredSpatie->activity_id)->update(['description' => 'altered external historic row']);
    $legacy = $manager->createVersion($model, 'updated', $native->activity_id);
    $db->table('model_versions')->where('id', $legacy->id)->update([
        'activity_provenance' => null, 'activity_correlation' => null, 'author_type' => $model->getMorphClass(), 'author_id' => $model->getKey(),
    ]);
    $legacyActivityId = $db->table('moontrail_activity_log')->insertGetId([
        'subject_type' => null, 'subject_id' => null, 'model_type' => $model->getMorphClass(), 'model_id' => $model->getKey(),
        'event'        => 'updated', 'properties' => json_encode(['attributes' => ['name' => 'legacy synthetic']]), 'causer_type' => null, 'causer_id' => null,
    ]);
    $manifest = (new VersionStore)->restoreManifest($db);

    (require packageMigration('2026_12_31_000008_widen_version_identity_keys.php'))->up();
    // Simulate process interruption after durable preparation and just one native DDL step.
    $widening = new IdentityWidening;
    (new ReflectionMethod($widening, 'prepare'))->invoke($widening, $db, 'native', 'moontrail_activity_log', true);
    $db->getSchemaBuilder()->table('moontrail_activity_log', static function (Blueprint $table): void {
        $table->string('subject_id', 64)->nullable()->change();
    });

    try {
        $logger->write($model, 'updated');

        throw new LogicException('Incomplete widening allowed an owned activity write.');
    } catch (RuntimeException) {
        // Prepared state must stay frozen until verified completion.
    }
    (require packageMigration('2026_12_31_000009_widen_native_activity_identity_keys.php'))->up();
    (require packageMigration('2026_12_31_000011_preserve_spent_activity_claims.php'))->up();
    $fresh = $native->fresh();
    $legacyActivity = MoonTrailActivity::query()->findOrFail($legacyActivityId);

    if ($legacyActivity->getRawOriginal('subject_id') !== null || $legacyActivity->getRawOriginal('subject_type') !== null
        || $legacyActivity->getRawOriginal('model_id') !== (string) $model->getKey() || $legacyActivity->getSubjectId() !== $model->getKey()
        || $legacy->fresh()->getRawOriginal('author_id') !== (string) $model->getKey()) {
        throw new RuntimeException('Legacy nullable subject/model fallback or original numeric author was not preserved.');
    }

    if (! $fresh->activity instanceof MoonTrailActivity || $fresh->getRawOriginal('activity_provenance') !== $proof
        || $fresh->activity->getRawOriginal('moontrail_version_binding') !== $claim
        || ! $valid->fresh()->activity instanceof MoonTrailActivity || $stale->fresh()->activity !== null || $legacy->fresh()->activity !== null) {
        throw new RuntimeException('Widening broke old native proof or re-signed stale/legacy activity.');
    }

    if ($spatie instanceof ModelVersion) {
        $metadata = $spatie->getAttribute('activity_provenance');
        (new ActivityProvenance)->assertWrite(ActivityWriteResult::recorded($spatie->activity_id, $metadata), $model, $spatie->event);

        if ($spatie->fresh()->getRawOriginal('activity_provenance') !== $spatie->getRawOriginal('activity_provenance')) {
            throw new RuntimeException('External Spatie proof metadata changed.');
        }
    }

    foreach ([$missingNative, $missingSpatie, $stale, $alteredSpatie] as $retiredVersion) {
        $retiredMetadata = $retiredVersion->getAttribute('activity_provenance');
        $receipt = $db->table('moontrail_activity_claims')->where('correlation', $retiredMetadata['correlation'])->first();

        if ($receipt === null || ! (bool) $receipt->retired || $receipt->binding !== $retiredMetadata['binding']
            || $retiredVersion->fresh()->getRawOriginal('activity_provenance') !== $retiredVersion->getRawOriginal('activity_provenance')) {
            throw new RuntimeException('Trustworthy historic missing/altered version evidence did not become a retired receipt. ' . json_encode([
                'driver'  => $retiredMetadata['driver'], 'exists' => $receipt !== null, 'retired' => (bool) ($receipt->retired ?? false),
                'binding' => ($receipt->binding ?? null) === $retiredMetadata['binding'], 'metadata' => $retiredVersion->fresh()->getRawOriginal('activity_provenance') === $retiredVersion->getRawOriginal('activity_provenance'),
            ], JSON_THROW_ON_ERROR));
        }
    }
    $after = (new VersionStore)->restoreManifest($db);

    if ($after['store_uuid'] !== $manifest['store_uuid'] || $after['ledgers'] !== $manifest['ledgers'] || $after['epoch'] === $manifest['epoch']) {
        throw new RuntimeException('Identity upgrade changed immutable ledger or failed epoch rotation.');
    }
    (require packageMigration('2026_12_31_000008_widen_version_identity_keys.php'))->up();
    (require packageMigration('2026_12_31_000009_widen_native_activity_identity_keys.php'))->up();
    (require packageMigration('2026_12_31_000011_preserve_spent_activity_claims.php'))->up();

    if ((new VersionStore)->restoreManifest($db) !== $after) {
        throw new RuntimeException('Replayed widening rotated a completed epoch.');
    }

    // A previously missing activity stays spent after its surviving historical version is pruned.
    foreach ([[$missingNative, 'moontrail_activity_log', $nativeRaw], [$missingSpatie, 'activity_log', $spatieRaw]] as [$lost, $table, $raw]) {
        $oldMetadata = $lost->getAttribute('activity_provenance');
        $lost->fresh()->delete();
        $raw['moontrail_version_binding'] = null;

        if ($table === 'moontrail_activity_log') {
            foreach (['subject_id', 'model_id', 'causer_id'] as $name) {
                if ($raw[$name] !== null) {
                    $raw[$name] = (string) $raw[$name];
                }
            }
        }
        $db->table($table)->insert($raw);

        try {
            $manager->recordObservedVersion($model, 'updated', ActivityWriteResult::recorded($lost->activity_id, $oldMetadata));

            throw new LogicException('Historic retired correlation was reused after its surviving version was pruned.');
        } catch (RuntimeException) {
            // Expected: durable receipt remains retired.
        }
    }
    // A native claim remains spent even after its original version is deleted.
    $valid->fresh()->delete();

    try {
        $manager->recordObservedVersion($model, 'updated', ActivityWriteResult::recorded($valid->activity_id, $valid->getAttribute('activity_provenance')));

        throw new LogicException('Widened migration released a spent native claim.');
    } catch (RuntimeException) {
        // Expected: the durable original claim remains.
    }
    $db->table('moontrail_activity_log')->where('id', $fresh->activity_id)->update(['description' => 'changed after upgrade']);

    if ($fresh->fresh()->activity !== null) {
        throw new RuntimeException('Changed native activity reused old attestation.');
    }
    $new = $logger->write($model, 'updated', ['causer' => $model]);
    $newVersion = $manager->recordObservedVersion($model, 'updated', $new)->fresh();

    if (($newVersion->getAttribute('activity_provenance')['codec'] ?? null) !== 'raw-v2' || ! $newVersion->activity instanceof MoonTrailActivity) {
        throw new RuntimeException('New post-widening record did not verify.');
    }
    echo "PASS {$driver}: exact legacy native/Spatie proof, original binding, immutable ledger and epoch, no altered/legacy-row re-sign, spent claim and new codec.", PHP_EOL;
    exit;
}

if ($mode === 'widen-reject') {
    $container['config']->set('moontrail.activity_logger', 'database');
    $model = ProvenanceProbeSubject::query()->findOrFail(1);
    $version = $model->versions()->firstOrFail();
    (require packageMigration('2026_12_31_000008_widen_version_identity_keys.php'))->up();
    $widening = new IdentityWidening;
    (new ReflectionMethod($widening, 'prepare'))->invoke($widening, $db, 'native', 'moontrail_activity_log', true);
    // Frozen external modification is never accepted as a fresh preflight attestation.
    $db->table('moontrail_activity_log')->where('id', $version->activity_id)->update(['description' => 'changed during freeze']);
    for ($i = 0; $i < 2; $i++) {
        try {
            $widening->migrate($db, native: true);

            throw new LogicException('Altered prepared data passed identity migration.');
        } catch (RuntimeException) {
            $store = $db->table('moontrail_version_store')->where('id', 1)->first();
            $state = $db->table('moontrail_identity_upgrades')->where('scope', 'native')->first();

            if ((int) $store->ready !== 0 || $state->phase !== 'prepared' || $store->epoch !== $state->prior_epoch) {
                throw new LogicException('Failed migration unexpectedly reactivated or rotated the store.');
            }
        }
    }
    echo "PASS {$driver}: altered frozen data and repeated resume remain denied, no reattestation or ready transition.", PHP_EOL;
    exit;
}

if ($mode === 'mixed-init') {
    $db->getSchemaBuilder()->create('probe_mixed_subjects', static function (Blueprint $table): void {
        $table->string('id', 64)->primary();
        $table->string('name');
        $table->timestamps();
    });
    // The host explicitly owns its external activity schema; no MoonTrail widening touches it.
    $db->getSchemaBuilder()->table('activity_log', static function (Blueprint $table): void {
        $table->string('subject_id', 64)->nullable()->change();
        $table->string('causer_id', 64)->nullable()->change();
    });
    exit;
}

if ($mode === 'verified-relations') {
    $container['config']->set('moontrail.versioning.max_versions', 0);
    $ids = ['723', (string) Str::uuid(), (string) Str::ulid()];

    foreach ($ids as $id) {
        $subject = RelationProbeSubject::query()->create(['id' => $id, 'name' => 'before']);
        $manager->createVersion($subject, 'created');
        $subject->update(['name' => 'after']);
        $manager->createVersion($subject, 'updated');
    }
    $subjects = RelationProbeSubject::query()->whereIn('id', $ids)->with(['versions.versionable', 'latestVersion'])->get();
    if ($subjects->count() !== 3) {
        throw new RuntimeException('Verified mixed eager parent count mismatch.');
    }
    foreach ($subjects as $subject) {
        if ($subject->versions->pluck('version')->all() !== [2, 1] || $subject->latestVersion?->version !== 2
            || $subject->latestVersion()->get()->count() !== 1 || $subject->latestVersion()->where('event', 'created')->first() !== null
            || $subject->versions->first()->versionable?->getKey() !== $subject->getKey()) {
            throw new RuntimeException('Verified mixed eager/latest/inverse mismatch.');
        }
    }
    $filtered = RelationProbeSubject::query()->whereIn('id', $ids)->with(['latestVersion' => static fn ($query) => $query->where('event', 'created')])->get();
    foreach ($filtered as $subject) {
        if ($subject->latestVersion !== null) {
            throw new RuntimeException('Latest relation incorrectly fell back to an older version.');
        }
    }
    $denied = false;
    try {
        RelationProbeSubject::query()->withCount('versions')->get();
    } catch (BadMethodCallException) {
        $denied = true;
    }
    if (! $denied) {
        throw new RuntimeException('Unverified correlated count was allowed.');
    }
    foreach ($subjects as $subject) {
        $subject->delete();
        $manager->recordHardDeletion($subject, null);
    }
    ModelVersion::query()->where('versionable_type', RelationProbeSubject::class)->update(['created_at' => \Illuminate\Support\Carbon::now()->subDays(100)]);
    $store = new VersionStore;
    $before = $store->restoreManifest($db);
    $count = $store->pruneBefore(\Illuminate\Support\Carbon::now()->subDays(90), RelationProbeSubject::class);
    if ($count !== 9 || $store->restoreManifest($db) !== $before
        || ModelVersion::query()->where('versionable_type', RelationProbeSubject::class)->exists()) {
        throw new RuntimeException('Known retired mixed payload retention or immutable manifest mismatch.');
    }
    echo "PASS {$driver}: verified eager decimal UUID ULID, exact latest and inverse, denied correlated count, age-pruned all 9 known retired payloads while retaining ledger/claims.\n";
    exit;
}

if ($mode === 'mixed-check') {
    $backend = $argv[2] ?? 'database';
    $container['config']->set('moontrail.activity_logger', $backend);
    $container['config']->set('moontrail.ui_adapter', 'headless');
    $container['config']->set('moontrail.auth_guard', 'probe');
    $container['config']->set('moontrail.authorization.isolated_connection', $db->getName());
    $container['config']->set('moontrail.versioning.max_versions', 0);
    $container['config']->set('moontrail.rollback.validation', 'none');
    $key = str_repeat('T', 32);
    $container['config']->set('app.key', $key);
    $container->instance('encrypter', new Encrypter($key, 'AES-256-CBC'));
    $actorKind = $argv[3] ?? ($backend === 'database' ? 'uuid' : 'ulid');
    $actorKey = match ($actorKind) {
        'decimal' => $backend === 'database' ? '818' : '819',
        'ulid'    => (string) Str::ulid(),
        default   => (string) Str::uuid(),
    };
    $actor = MixedProbeSubject::query()->create(['id' => $actorKey, 'name' => 'actor']);
    $container->instance('auth', new class($actor)
    {
        public function __construct(private readonly Model $actor) {}

        public function guard(string $name): self
        {
            return $this;
        }

        public function check(): bool
        {
            return true;
        }

        public function user(): Model
        {
            return $this->actor;
        }
    });
    $gate = new Gate($container, static fn () => $actor);
    $gate->policy(MixedProbeSubject::class, LedgerProbePolicy::class);
    $container->instance(Illuminate\Contracts\Auth\Access\Gate::class, $gate);
    $container->instance(VersionManagerContract::class, $manager);
    $container->instance(RollbackStrategyContract::class, new RollbackService($manager, new MoonTrailLogger));
    $rollback = new ConfirmedRollback;

    if ($backend === 'spatie') {
        $status = new ActivityLogStatus($container['config']);
        $causer = new CauserResolver($container['config'], new AuthManager($container));
        $causer->resolveUsing(static fn (): Model => $actor);
        $container->bind(PendingActivityLog::class, static function () use ($container, $status, $causer): PendingActivityLog {
            return new PendingActivityLog(new ProtectedSpatieLogger($container['config'], $status, new LogBatch, $causer), $status);
        });
        Activity::creating(SpatiePrivacyBoundary::sanitize(...));
        $logger = new SpatieActivityLogger;
        $activityClass = Activity::class;
    } else {
        $logger = new DatabaseActivityLogger;
        $activityClass = MoonTrailActivity::class;
    }

    foreach ([$backend === 'database' ? '980' : '981', (string) Str::uuid(), (string) Str::ulid()] as $id) {
        $container['config']->set('moontrail.versioning.max_versions', 0);
        $model = MixedProbeSubject::query()->create(['id' => $id, 'name' => 'before']);
        $result = $logger->write($model, 'created', ['causer' => $actor]);
        $target = $manager->recordObservedVersion($model, 'created', $result)->fresh();
        $model->update(['name' => 'after']);
        $manager->recordObservedVersion($model, 'updated', $logger->write($model, 'updated', ['causer' => $actor]));
        $activity = $target->activity;

        if (! $activity instanceof $activityClass || $target->versionable_id !== $id || $target->author_id !== $actor->id
            || $activity->getRawOriginal('subject_id') !== $id || $activity->getRawOriginal('causer_id') !== $actor->id) {
            throw new RuntimeException('Mixed identity or provenance did not roundtrip exactly.');
        }
        $token = $rollback->issue($target->id, $model, 'mixed-probe');
        $rollback->confirm($target->id, $token, $model, 'mixed-probe');
        $model->refresh();

        if ($model->name !== 'before' || (new VersionStore)->query($model)->count() !== 3) {
            throw new RuntimeException('Mixed identity confirmed rollback failed.');
        }
        $container['config']->set('moontrail.versioning.max_versions', 1);
        $next = $manager->createVersion($model, 'updated');

        if ($next->version !== 4 || (new VersionStore)->query($model)->count() !== 1) {
            throw new RuntimeException('Mixed identity retention failed.');
        }
        (new VersionStore)->pruneBefore(now()->addDay(), MixedProbeSubject::class);
        $next = $manager->createVersion($model, 'updated');

        if ($next->version !== 5) {
            throw new RuntimeException('Mixed identity sequence reused after retention.');
        }
        $raw = $activity->getRawOriginal();
        $proof = $target->getAttribute('activity_provenance');
        $store = new VersionStore;
        $before = $store->restoreManifest($db);
        $command = new PruneMoonTrailCommand(new ActivityModelResolver(ActivityRuntime::current()), new MoonTrailLogger);
        $query = $activityClass::query()->whereKey($activity->getKey());

        if ((new ReflectionMethod($command, 'pruneOwnedActivityBatch'))->invoke($command, $query, new $activityClass) !== 1
            || $activityClass::query()->whereKey($activity->getKey())->exists()) {
            throw new RuntimeException('Physical activity retention did not remove the payload.');
        }
        $after = $store->restoreManifest($db);

        if ($after['ledgers'] !== $before['ledgers'] || $before['activity_claims'] === $after['activity_claims']) {
            throw new RuntimeException('Spent receipt retirement was not included in latest manifest.');
        }

        try {
            $store->rotateRestoredEpoch($db, $before);

            throw new LogicException('Stale spent claim manifest accepted.');
        } catch (RuntimeException) {
            // Expected: receipt retirement changed without an append.
        }
        $raw['moontrail_version_binding'] = null;
        $db->table($activity->getTable())->insert($raw);

        try {
            $manager->recordObservedVersion($model, 'created', ActivityWriteResult::recorded($activity->getKey(), $proof));

            throw new LogicException('Physical retention released an immutable claim.');
        } catch (RuntimeException) {
            // Expected: original receipt remains spent and retired.
        }
    }
    echo "PASS {$driver}/{$backend}: actual decimal UUID ULID subjects, {$actorKind} actor/causer/author, verified activity, confirmed rollback, limit1/prune-all monotonic and activity claim retirement with stale backup denial.", PHP_EOL;
    exit;
}

if ($mode === 'runtime-switch-check') {
    $configured = $argv[2] ?? 'none';
    $container['config']->set('moontrail.activity_logger', $configured);
    // Each invocation starts a new process/container application runtime.
    $runtime = ActivityRuntime::current();
    $expectedDriver = $configured === 'auto' ? 'spatie' : $configured;

    if ($runtime->resolvedDriver !== $expectedDriver) {
        throw new RuntimeException('Unexpected effective runtime after process restart.');
    }
    $model = ProvenanceProbeSubject::query()->findOrFail(1);
    $versions = $model->versions()->orderBy('version')->get();

    if ($versions->count() !== 2 || $versions[0]->activity_id !== $versions[1]->activity_id) {
        throw new RuntimeException('Expected two versions with overlapping native/Spatie numeric activity IDs.');
    }
    $activityQueries = 0;
    $dispatcher->listen(QueryExecuted::class, static function ($query) use (&$activityQueries): void {
        if (str_contains($query->sql, 'activity_log')) {
            $activityQueries++;
        }
    });

    foreach ($versions as $version) {
        $record = $version->activity;
        $recorded = $version->getAttribute('activity_provenance')['driver'];

        if ($recorded === $expectedDriver) {
            $class = $recorded === 'database' ? MoonTrailActivity::class : Activity::class;

            if (! $record instanceof $class || $record->getKey() !== $version->activity_id || $record->getRawOriginal('moontrail_correlation') !== $version->getAttribute('activity_provenance')['correlation']) {
                throw new RuntimeException('Verified activity relation did not resolve exact same-driver record.');
            }
        } elseif ($record !== null) {
            throw new RuntimeException('Old numeric ID rebound across activity drivers.');
        }
    }

    if ($expectedDriver === 'none' && $activityQueries !== 0) {
        throw new RuntimeException('None runtime queried activity storage.');
    }
    $before = $activityQueries;
    $eager = ModelVersion::query()->with('activity')->get();

    if ($eager->contains(static fn (ModelVersion $version): bool => $version->activity !== null) || $activityQueries !== $before) {
        throw new RuntimeException('Eager numeric relationship should remain explicitly unsupported.');
    }
    echo "PASS {$driver}: fresh process {$configured} runtime, exact activity provenance or denial, no numeric ID rebind/unsafe eager lookup.", PHP_EOL;
    exit;
}

if (str_starts_with($mode, 'provenance-')) {
    $backend = $argv[2] ?? 'database';
    $container['config']->set('moontrail.activity_logger', $backend);
    $container['config']->set('moontrail.versioning.max_versions', 0);
    $container['config']->set('activitylog', ['enabled' => true, 'default_auth_driver' => null, 'default_log_name' => 'default', 'activity_model' => Activity::class, 'table_name' => 'activity_log', 'database_connection' => $db->getName()]);

    if ($backend === 'spatie') {
        $status = new ActivityLogStatus($container['config']);
        $causer = new CauserResolver($container['config'], new AuthManager($container));
        $causer->resolveUsing(static fn (): null => null);
        $container->bind(PendingActivityLog::class, static function () use ($container, $status, $causer): PendingActivityLog {
            $protected = new ProtectedSpatieLogger($container['config'], $status, new LogBatch, $causer);

            return new PendingActivityLog($protected, $status);
        });
        Activity::creating(SpatiePrivacyBoundary::sanitize(...));
        $logger = new SpatieActivityLogger;
        $activityClass = Activity::class;
    } else {
        $logger = new DatabaseActivityLogger;
        $activityClass = MoonTrailActivity::class;
    }
    $observer = new MoonTrailObserver($manager, $logger, new MoonTrailLogger);
    $container->instance(MoonTrailObserver::class, $observer);
    ProvenanceProbeSubject::observe($observer);
    $model = ProvenanceProbeSubject::query()->findOrFail(1);

    if ($mode === 'provenance-update') {
        $db->transaction(function () use ($model, $argv): void {
            $model->update(['name' => $argv[3], 'payload' => ['z' => $argv[3], 'a' => ['count' => 1, 'flag' => true]], 'amount' => 12.5, 'ratio' => 0.125, 'enabled' => true]);
        });
        exit;
    }

    if ($mode === 'provenance-check') {
        $versions = $model->versions()->orderBy('version')->get();

        if ($versions->count() !== 2) {
            throw new RuntimeException('Expected two committed observed versions.');
        }
        // A later unrelated log for the same subject must not replace any immutable link.
        $later = $logger->log($model, 'updated', ['attributes' => ['name' => 'unrelated']]);
        $proof = new ActivityProvenance;

        foreach ($versions as $version) {
            $metadata = $version->getAttribute('activity_provenance');
            $activity = $activityClass::query()->findOrFail($version->activity_id);
            $properties = $activity->properties;

            if ($metadata['status'] !== 'recorded' || $version->activity_id === $later || $metadata['correlation'] !== $activity->getRawOriginal('moontrail_correlation') || $metadata['binding'] !== $activity->getRawOriginal('moontrail_version_binding') || $version->snapshot['name'] !== data_get($properties, 'attributes.name') || data_get($version->snapshot, 'payload.z') !== data_get($properties, 'attributes.payload.z')) {
                throw new RuntimeException('Observed version associated with incorrect operation. ' . json_encode(['status' => $metadata['status'], 'id' => $version->activity_id, 'later' => $later, 'correlation_match' => ($metadata['correlation'] ?? null) === $activity->getRawOriginal('moontrail_correlation'), 'snapshot' => $version->snapshot['name'], 'attribute' => data_get($properties, 'attributes.name')]));
            }
            $proof->assertWrite(ActivityWriteResult::recorded($version->activity_id, $metadata), $model, $version->event);

            foreach (['amount' => 12.5, 'ratio' => 0.125, 'enabled' => 1.0] as $field => $expected) {
                if (! array_key_exists($field, $version->snapshot) || ! array_key_exists($field, $properties['attributes']) || (float) $version->snapshot[$field] !== $expected || (float) $properties['attributes'][$field] !== $expected) {
                    throw new RuntimeException('Declared scalar cast audit values are missing or inconsistent.');
                }
            }
        }
        $before = $activityClass::query()->count();
        // A declared decimal cast must not round away a real stale difference.
        $captured = $model->getAttributes();

        foreach ([['amount' => '12.501'], ['ratio' => 0.125000000000001], ['enabled' => 'false']] as $stale) {
            $model->setRawAttributes(array_replace($captured, $stale));
            $observer->updated($model);
        }
        $model->setRawAttributes($captured, true);
        $db->table('probe_subjects')->where('id', 1)->update(['amount' => 12.51]);
        $observer->updated($model);

        if ($activityClass::query()->count() !== $before || $model->versions()->count() !== 2) {
            throw new RuntimeException('Scalar normalization accepted a stale scalar source event.');
        }
        $model->refresh();
        $events = [];
        $dispatcher->listen(ActivityLogged::class, static function () use (&$events): void {
            $events[] = 'activity';
        });
        $dispatcher->listen(VersionCreated::class, static function () use (&$events): void {
            $events[] = 'version';
        });
        $db->beginTransaction();
        $model->update(['name' => 'outer rollback']);

        if ($events !== [] || $activityClass::query()->count() !== $before + 1) {
            throw new RuntimeException('Owned audit pair escaped before outer commit.');
        }
        $db->rollBack();

        if ($events !== [] || $activityClass::query()->count() !== $before || $model->versions()->count() !== 2) {
            throw new RuntimeException('Owned audit pair survived outer rollback.');
        }
        $model->refresh();
        ModelVersion::creating(static fn (): bool => false);
        $model->update(['name' => 'version veto']);

        if ($activityClass::query()->count() !== $before || $model->versions()->count() !== 2 || $events !== []) {
            throw new RuntimeException('Owned activity survived version veto.');
        }
        ModelVersion::flushEventListeners();
        $activityClass::creating(static function () use ($db): void {
            $db->table('nonexistent_synthetic_table')->insert(['bad' => 1]);
        });
        $model->update(['name' => 'logger failed']);
        $failed = $model->versions()->orderByDesc('version')->firstOrFail();

        if ($failed->getAttribute('activity_provenance')['status'] !== 'failed' || $failed->activity_id !== null || $activityClass::query()->count() !== $before || $events !== ['version']) {
            throw new RuntimeException('Failed logger outcome was not recorded atomically without a guessed link.');
        }
        (require packageMigration('2026_12_31_000007_add_activity_provenance.php'))->up();

        if ($model->versions()->count() !== 3) {
            throw new RuntimeException('Repeat provenance migration lost records.');
        }
        $retained = $versions->firstOrFail();
        $metadata = $retained->getAttribute('activity_provenance');
        $reused = ActivityWriteResult::recorded($retained->activity_id, $metadata);
        $retained->delete();

        try {
            $manager->recordObservedVersion($model, $retained->event, $reused);

            throw new LogicException('A pruned version released its immutable activity claim.');
        } catch (RuntimeException) {
            // Correct: the claim lives on the activity row, independent of version retention.
        }

        if ((int) $db->table('moontrail_version_ledger')->where('subject_type', $model->getMorphClass())->value('high_water') !== 3) {
            throw new RuntimeException('Rejected claim reuse changed the version sequence.');
        }
        echo "PASS {$driver}/{$backend}: two actual source-event workers exact correlations and declared scalar values; stale scalar rejected; later unrelated log ignored, outer rollback and version veto atomic, SQL logger failure savepoint explicit, migration replay and retention-proof claim.", PHP_EOL;
        exit;
    }
}

if (str_starts_with($mode, 'rollback-')) {
    // Real package capability and SQL; synthetic fixed actor + guard only, no network/production accounts.
    $container['config']->set('moontrail.ui_adapter', 'headless');
    $container['config']->set('moontrail.auth_guard', 'probe');
    $container['config']->set('moontrail.authorization.isolated_connection', $db->getName());
    $container['config']->set('moontrail.versioning.max_versions', 0);
    $key = str_repeat('T', 32);
    $container['config']->set('app.key', $key);
    $container->instance('encrypter', new Encrypter($key, 'AES-256-CBC'));
    $container->instance('auth', new class($subject)
    {
        public function __construct(private readonly Model $actor) {}

        public function guard(string $name): self
        {
            return $this;
        }

        public function check(): bool
        {
            return true;
        }

        public function user(): Model
        {
            return $this->actor;
        }
    });
    $gate = new Gate($container, static fn () => $subject);
    $gate->policy(LedgerProbeSubject::class, LedgerProbePolicy::class);
    $container->instance(Illuminate\Contracts\Auth\Access\Gate::class, $gate);
    $container->instance(VersionManagerContract::class, $manager);
    $container->instance(RollbackStrategyContract::class, new RollbackService($manager, new MoonTrailLogger));
    $rollback = new ConfirmedRollback;

    if ($mode === 'rollback-prepare') {
        $target = $manager->createVersion($subject, 'created');
        $subject->update(['name' => 'current']);
        $manager->createVersion($subject, 'updated');
        file_put_contents('/tmp/probe-rollback-token.json', json_encode(['id' => $target->id, 'token' => $rollback->issue($target->id, $subject, 'probe-context')], JSON_THROW_ON_ERROR));
        exit;
    }

    if ($mode === 'rollback-race') {
        $input = json_decode(file_get_contents('/tmp/probe-rollback-token.json'), true, 512, JSON_THROW_ON_ERROR);

        try {
            $rollback->confirm($input['id'], $input['token'], $subject, 'probe-context');
            echo 'SUCCESS', PHP_EOL;
        } catch (RollbackConflictException) {
            echo 'CONFLICT', PHP_EOL;
        }
        exit;
    }

    if ($mode === 'rollback-check') {
        if ($subject->name !== 'synthetic' || (int) $db->table('moontrail_version_ledger')->value('high_water') !== 3 || $db->table('moontrail_rollback_consumptions')->count() !== 1 || ModelVersion::query()->count() !== 3) {
            throw new RuntimeException('Concurrent rollback did not commit exactly one outcome.');
        }
        $target = ModelVersion::query()->where('version', 2)->firstOrFail();
        $token = $rollback->issue($target->id, $subject, 'probe-context');
        $events = [];
        $dispatcher->listen(VersionCreated::class, static function () use (&$events): void {
            $events[] = 'version';
        });
        $dispatcher->listen(ModelRolledBack::class, static function () use (&$events): void {
            $events[] = 'rollback';
        });
        $db->beginTransaction();
        $rollback->confirm($target->id, $token, $subject, 'probe-context');

        if ($events !== [] || $subject->fresh()->name !== 'current') {
            throw new RuntimeException('Rollback events escaped before outer commit.');
        }
        $db->rollBack();

        if ($events !== [] || $subject->fresh()->name !== 'synthetic' || $db->table('moontrail_rollback_consumptions')->count() !== 1 || (int) $db->table('moontrail_version_ledger')->value('high_water') !== 3) {
            throw new RuntimeException('Outer rollback leaked writes or notifications.');
        }
        $rollback->confirm($target->id, $token, $subject, 'probe-context');

        if ($events !== ['version', 'rollback'] || $subject->fresh()->name !== 'current' || (int) $db->table('moontrail_version_ledger')->value('high_water') !== 4 || $db->table('moontrail_rollback_consumptions')->count() !== 2) {
            throw new RuntimeException('Successful commit notification or ledger mismatch.');
        }
        // Repeat additive migration after actual receipts exist (interrupted migration metadata recovery).
        (require packageMigration('2026_12_31_000006_create_rollback_consumptions.php'))->up();

        if ($db->table('moontrail_rollback_consumptions')->count() !== 2) {
            throw new RuntimeException('Receipt migration lost committed consumptions.');
        }
        echo "PASS {$driver}: concurrent confirmation exactly one, outer rollback atomic, subsequent commit notifications once.", PHP_EOL;
        exit;
    }
}

if ($mode === 'rr-a') {
    $db->beginTransaction();
    // Establish the outer RR snapshot before session B allocates the first ledger.
    $db->table('moontrail_version_ledger')->count();
    $store = new VersionStore;
    $oldManifest = $store->restoreManifest($db);
    touch('/tmp/moontrail-rr-ready');
    for ($i = 0; $i < 300 && ! file_exists('/tmp/moontrail-rr-done'); $i++) {
        usleep(100000);
        clearstatcache();
    }

    if (! file_exists('/tmp/moontrail-rr-done')) {
        throw new RuntimeException('Session B timeout.');
    }

    try {
        $store->rotateRestoredEpoch($db, $oldManifest);

        throw new LogicException('Stale restore manifest unexpectedly accepted in outer RR.');
    } catch (RuntimeException) {
        // Current locking manifest must observe session B's committed ledger.
    }
    $version = $manager->createVersion($subject, 'updated', 1);
    $db->commit();

    if ($version->version !== 2 || ModelVersion::query()->count() !== 1 || (int) ModelVersion::query()->max('version') !== 2) {
        throw new RuntimeException('Outer RR retention mismatch.');
    }
    echo 'PASS MySQL outer RR stale snapshot/restore manifest: highwater 2, one retained version.',PHP_EOL;
    exit;
}

if ($mode === 'rr-b') {
    for ($i = 0; $i < 300 && ! file_exists('/tmp/moontrail-rr-ready'); $i++) {
        usleep(100000);
        clearstatcache();
    }

    if (! file_exists('/tmp/moontrail-rr-ready')) {
        throw new RuntimeException('Session A timeout.');
    }

    if ($manager->createVersion($subject, 'updated', 1)->version !== 1) {
        throw new RuntimeException('Session B allocation mismatch.');
    }
    touch('/tmp/moontrail-rr-done');
    exit;
}

if ($mode === 'append') {
    // All workers independently connect to the same synthetic DB and allocate under the real package service.
    $v = $manager->createVersion($subject, 'updated', 1);
    echo $v->version,PHP_EOL;
    exit;
}

if ($mode === 'prune') {
    (new VersionStore)->pruneBefore(new DateTimeImmutable('+1 day'));
    exit;
}

if ($mode === 'check-concurrent') {
    $expected = (int) $argv[2];

    if ((int) $db->table('moontrail_version_ledger')->value('high_water') !== $expected || ModelVersion::query()->count() > 1 || $manager->createVersion($subject, 'updated', 1)->version !== $expected + 1) {
        throw new RuntimeException('Concurrent prune and append violated monotonicity.');
    }
    echo "PASS {$driver}: concurrent prune/append, next sequence ",$expected + 1,PHP_EOL;
    exit;
}

if ($mode === 'check') {
    $n = (int) ($argv[2] ?? 6);
    $high = (int) $db->table('moontrail_version_ledger')->value('high_water');

    if ($high !== $n || ModelVersion::query()->count() !== 1 || (int) ModelVersion::query()->max('version') !== $n) {
        throw new RuntimeException("Unexpected retained version/highwater: {$high}, expected {$n}.");
    }
    // Prune every retained row, then assert sequence remains monotonic.
    (new VersionStore)->pruneBefore(new DateTimeImmutable('+1 day'));

    if ($manager->createVersion($subject, 'updated', 1)->version !== $n + 1) {
        throw new RuntimeException('Sequence reused after prune-all.');
    }
    $container['config']->set('moontrail.versioning.overflow_strategy', 'prevent');

    try {
        $manager->createVersion($subject, 'updated', 1);

        throw new RuntimeException('Prevent failed.');
    } catch (VersionLimitExceededException) {
        if ((int) $db->table('moontrail_version_ledger')->value('high_water') !== $n + 1 || ModelVersion::query()->count() !== 1) {
            throw new RuntimeException('Prevent mutated store.');
        }
    }
    $container['config']->set('moontrail.versioning.overflow_strategy', 'delete_oldest');
    $dispatcher->listen('eloquent.creating: ' . ModelVersion::class, static fn (): bool => false);

    try {
        $manager->createVersion($subject, 'updated', 1);

        throw new LogicException('Expected injected append failure.');
    } catch (RuntimeException) {
        if ((int) $db->table('moontrail_version_ledger')->value('high_water') !== $n + 1 || ModelVersion::query()->count() !== 1 || (int) ModelVersion::query()->max('version') !== $n + 1) {
            throw new RuntimeException('Failed append mutated ledger or retained history.');
        }
    }
    echo "PASS {$driver}: {$n} highwater; concurrent unique append allocations, prune-all, prevent, injected append rollback.",PHP_EOL;
}
