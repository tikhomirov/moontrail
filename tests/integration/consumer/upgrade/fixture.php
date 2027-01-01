<?php

declare(strict_types=1);

use App\Models\UpgradeSubject;
use App\Models\UpgradeUnattested;
use App\Models\User;
use Composer\InstalledVersions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use MoonShine\MoonTrail\Contracts\ConfirmedRollbackContract;
use MoonShine\MoonTrail\Contracts\VersionManagerContract;
use MoonShine\MoonTrail\Exceptions\RollbackConflictException;
use MoonShine\MoonTrail\Http\Controllers\ActivityController;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Provenance\ActivityProvenance;
use MoonShine\MoonTrail\Provenance\ActivityWriteStatus;
use MoonShine\MoonTrail\Versioning\VersionStore;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpKernel\Exception\HttpException;

require '/work/app/vendor/autoload.php';
$app = require '/work/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function evidence(string $name, array $value): void
{
    file_put_contents('/work/' . $name . '.json', json_encode($value, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
}

function readEvidence(string $name): array
{
    return json_decode(file_get_contents('/work/' . $name . '.json'), true, flags: JSON_THROW_ON_ERROR);
}

function normalized(mixed $value): mixed
{
    if (is_array($value)) {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            $value[$key] = normalized($item);
        }
    }

    return $value;
}

/** Logical value equality across additive ID widening, JSON and database dump/restore. */
function rowEvidence(array $columns): array
{
    $result = [];

    foreach ($columns as $table => $fields) {
        $rows = [];
        $pk = in_array('id', $fields, true) ? 'id' : (array_values(array_intersect(['identity_digest', 'correlation', 'nonce_digest', 'scope'], $fields))[0] ?? throw new RuntimeException('Unexpected fixture primary key.'));

        foreach (DB::table($table)->select($fields)->orderBy($pk)->get() as $row) {
            $data = (array) $row;

            foreach ($data as $key => $value) {
                if ($value !== null && in_array($key, ['snapshot', 'properties', 'metadata', 'activity_provenance'], true)) {
                    $data[$key] = normalized(json_decode((string) $value, true, flags: JSON_THROW_ON_ERROR));
                } elseif ($value !== null && ($key === 'id' || str_ends_with($key, '_id') || $key === 'version' || $key === 'batch' || $key === 'rollback_to_version')) {
                    $data[$key] = (string) $value;
                } elseif ($key === 'is_rollback') {
                    $data[$key] = (bool) $value;
                }
            }
            $rows[$pk === 'id' ? (string) $row->id : hash('sha256', (string) $row->{$pk})] = hash('sha256', json_encode(normalized($data), JSON_THROW_ON_ERROR));
        }
        $result[$table] = ['count' => count($rows), 'rows' => $rows, 'sha256' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR))];
    }

    return $result;
}

function hostHashes(): array
{
    $root = '/work/app';
    $hashes = [];

    foreach (['app', 'bootstrap', 'config', 'database/migrations', 'database/factories', 'database/seeders', 'resources', 'routes', 'public'] as $directory) {
        if (! is_dir($root . '/' . $directory)) {
            continue;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = mb_substr($file->getPathname(), mb_strlen($root) + 1);

            if (str_starts_with($name, 'bootstrap/cache/')) {
                continue; // Generated runtime cache, not host source.
            }
            check(! $file->isLink() && $file->isFile(), 'Unexpected host fixture source entry.');
            $hashes[$name] = hash_file('sha256', $file->getPathname());
        }
    }
    ksort($hashes);

    return $hashes;
}

function tableInventory(): array
{
    $tables = [];

    foreach (Schema::getTables() as $table) {
        $name = $table['name'];
        $tables[$name] = DB::table($name)->count();
    }
    ksort($tables);

    return $tables;
}

function activityKeyTypes(string $table): array
{
    $types = array_column(Schema::getColumns($table), 'type_name', 'name');

    return array_intersect_key($types, array_flip(['subject_id', 'model_id', 'causer_id']));
}

function fixtureState(string $activityTable): array
{
    $columns = [];

    foreach (array_unique(['users', 'upgrade_subjects', 'upgrade_unattested', 'model_versions', $activityTable, 'moontrail_activity_log', 'migrations', 'moontrail_version_store', 'moontrail_version_ledger', 'moontrail_rollback_consumptions', 'moontrail_identity_upgrades', 'moontrail_activity_codec_attestations', 'moontrail_activity_claims']) as $table) {
        if (Schema::hasTable($table)) {
            $columns[$table] = Schema::getColumnListing($table);
        }
    }

    return ['columns' => $columns, 'tables' => rowEvidence($columns), 'inventory' => tableInventory(), 'host' => hostHashes(), 'lock_sha256' => hash_file('sha256', '/work/app/composer.lock')];
}

function assertRestored(array $state): void
{
    check(rowEvidence($state['columns']) === $state['tables'] && tableInventory() === $state['inventory']
        && hostHashes() === $state['host'] && hash_file('sha256', '/work/app/composer.lock') === $state['lock_sha256'], 'Complete logical backup or host source mismatch.');
}

function authenticate(): void
{
    Auth::guard('web')->setUser(User::query()->where('email', 'upgrade@example.test')->firstOrFail());
}

$mode = $argv[1];
$driver = $argv[2];
$backend = $argv[3];
$activityTable = $backend === 'database' ? 'moontrail_activity_log' : 'activity_log';
check(DB::connection()->getDriverName() === $driver && DB::connection()->getDatabaseName() === ($driver === 'sqlite' ? '/work/app/database/upgrade.sqlite' : 'probe'), 'Refusing non-fixture database.');
check($driver === 'sqlite' || DB::connection()->getConfig('host') === 'probe-db', 'Refusing non-fixture host.');
check(config('moontrail.activity_logger') === $backend && config('moontrail.ui_adapter') === 'headless', 'Unexpected actual adapter/backend.');

if ($mode === 'old-seed') {
    check(! Schema::hasTable('moontrail_version_ledger'), 'Old package unexpectedly has candidate ledger.');
    User::query()->create(['name' => 'Synthetic upgrade actor', 'email' => 'upgrade@example.test', 'password' => Hash::make('synthetic-only-password')]);
    authenticate();
    Carbon::setTestNow(now()->subDays(120));
    $subject = UpgradeSubject::query()->create(['name' => 'Historical', 'amount' => '12.50', 'metadata' => ['visible' => 'old', 'token' => 'Q1D_SYNTHETIC_OLD_PRIVATE']]);
    Carbon::setTestNow();
    $subject->update(['name' => 'Second', 'amount' => '13.75', 'metadata' => ['visible' => 'second', 'token' => 'Q1D_SYNTHETIC_CURRENT_PRIVATE']]);
    $subject->update(['name' => 'Third', 'amount' => '14.25']);
    // Genuine old VersionManager fallback: a version-only call would reuse
    // the most recent subject activity. Never fabricate a recorded proof.
    $ambiguous = app(VersionManagerContract::class)->createVersion($subject, 'updated');
    UpgradeUnattested::query()->create(['name' => 'Unattested', 'amount' => '4.20', 'metadata' => ['visible' => 'unknown', 'token' => 'Q1D_SYNTHETIC_UNATTESTED_PRIVATE']]);
    check($subject->currentVersionNumber() === 4 && $ambiguous->activity_id === $subject->versions()->where('version', 3)->firstOrFail()->activity_id, 'Old actual ambiguous fallback not reproduced.');
    check(DB::table($activityTable)->count() === 4 && ModelVersion::query()->count() === 5, 'Old Eloquent activity/version count differs.');
    check(str_contains((string) json_encode(DB::table('model_versions')->pluck('snapshot')), 'Q1D_SYNTHETIC_OLD_PRIVATE'), 'Old nested snapshot privacy behavior did not reproduce.');
    check(str_contains((string) json_encode(DB::table($activityTable)->pluck('properties')), 'Q1D_SYNTHETIC_CURRENT_PRIVATE'), 'Old nested activity privacy behavior did not reproduce.');
    file_put_contents('/work/old-seed.passed', 'PASS');
    echo "PASS actual released Eloquent old history and ambiguous fallback\n";
    exit;
}

if ($mode === 'old-check') {
    $subject = UpgradeSubject::query()->findOrFail(1);
    $v1 = $subject->versions()->where('version', 1)->firstOrFail();
    check($v1->activity_id !== null && ! DB::table($activityTable)->where('id', $v1->activity_id)->exists(), 'Old real activity retention did not produce orphan link.');
    check(DB::table($activityTable)->count() === 3 && ModelVersion::query()->count() === 5, 'Unexpected old retained rows.');
    $state = fixtureState($activityTable);
    $types = array_column(Schema::getColumns('model_versions'), 'type_name', 'name');
    check(str_contains(mb_strtolower((string) ($types['versionable_id'] ?? '')), 'int'), 'Expected actual old numeric morph key.');
    check(! Schema::hasColumn('model_versions', 'identity_digest') && ! Schema::hasTable('moontrail_version_store'), 'Not historical schema.');
    $published = require '/work/app/config/moontrail.php';
    $uiPresent = array_key_exists('ui_adapter', $published);
    check($uiPresent !== ($driver === 'sqlite' && $backend === 'database'), 'Unexpected historical host configuration shape.');
    evidence('old-state', $state + ['old_identity_type' => $types['versionable_id'], 'activity_identity_types' => activityKeyTypes($activityTable), 'published_ui_adapter_present' => $uiPresent, 'runtime' => ['php' => PHP_VERSION, 'laravel' => InstalledVersions::getPrettyVersion('laravel/framework'), 'database' => DB::connection()->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION), 'spatie' => InstalledVersions::isInstalled('spatie/laravel-activitylog') ? InstalledVersions::getPrettyVersion('spatie/laravel-activitylog') : null]]);
    file_put_contents('/work/old-check.passed', 'PASS');
    echo "PASS actual old retained rows, host migration/config checksums\n";
    exit;
}

if ($mode === 'old-verify') {
    assertRestored(readEvidence('old-state'));
    evidence('normal-old-proof', ['verified' => true]);
    exit;
}

if ($mode === 'old-restore') {
    $before = readEvidence('old-state');
    assertRestored($before);
    authenticate();
    $subject = UpgradeSubject::query()->findOrFail(1);
    $subject->update(['name' => 'Restored-old-runtime']);
    check($subject->currentVersionNumber() === 5 && DB::table($activityTable)->count() === 4, 'Restored old package failed actual write.');
    evidence('old-restore', ['verified' => true, 'restored_version' => 5, 'old_state_hash' => hash_file('sha256', '/work/old-state.json')]);
    exit;
}

if ($mode === 'interrupt') {
    // Throw after the actual durable prepare transaction commits, not before.
    // The following live Artisan migration is deliberately interrupted by the
    // isolated host. No package implementation is replaced.
    $interrupted = false;
    Event::listen(TransactionCommitted::class, static function () use (&$interrupted): void {
        if (Schema::hasTable('moontrail_identity_upgrades')
            && DB::table('moontrail_identity_upgrades')->where('scope', 'core')->where('phase', 'prepared')->exists()) {
            $interrupted = true;

            throw new RuntimeException('Synthetic migration interruption after commit.');
        }
    });

    try {
        $rc = Artisan::call('migrate', ['--path' => 'vendor/tikhomirov/moontrail/database/migrations/2026_12_31_000008_widen_version_identity_keys.php', '--force' => true]);
        check($rc !== 0, 'Expected interrupted migration failure.');
    } catch (RuntimeException $exception) {
        check($interrupted && $exception->getMessage() === 'Synthetic migration interruption after commit.', 'Unexpected interruption error.');
    }
    $state = DB::table('moontrail_identity_upgrades')->where('scope', 'core')->first();
    $store = DB::table('moontrail_version_store')->where('id', 1)->first();
    check($interrupted && $state?->phase === 'prepared' && (int) $store?->ready === 0 && $state->prior_epoch === $store->epoch, 'Durable prepared freeze missing.');
    $count = ModelVersion::query()->count();
    $denied = false;

    try {
        app(VersionManagerContract::class)->createVersion(UpgradeSubject::query()->findOrFail(1), 'updated');
    } catch (RuntimeException $exception) {
        $denied = $exception->getMessage() === 'Version store is unavailable or has changed origin.';
    }
    check($denied && ModelVersion::query()->count() === $count, 'Frozen version writer did not fail closed.');
    evidence('interrupted-state', fixtureState($activityTable));
    evidence('interrupt', ['prepared' => true, 'ready' => false, 'store_uuid' => $store->store_uuid, 'prior_epoch' => $store->epoch, 'version_count' => $count, 'writer_denied' => true]);
    echo "PASS actual interrupted migration after durable freeze; writer denied\n";
    exit;
}

if ($mode === 'changed-interrupt') {
    $proof = readEvidence('interrupt');
    assertRestored(readEvidence('interrupted-state'));
    $restored = DB::table('moontrail_version_store')->where('id', 1)->first();
    check($restored->store_uuid === $proof['store_uuid'] && $restored->epoch === $proof['prior_epoch'] && (int) $restored->ready === 0, 'Interrupted backup origin mismatch.');
    $row = DB::table('model_versions')->where('versionable_type', 'upgrade-subject')->orderBy('id')->first();
    $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
    $snapshot['name'] = 'Changed during synthetic freeze';
    DB::table('model_versions')->where('id', $row->id)->update(['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
    $denied = false;

    try {
        $rc = Artisan::call('migrate', ['--path' => 'vendor/tikhomirov/moontrail/database/migrations/2026_12_31_000008_widen_version_identity_keys.php', '--force' => true]);
        $denied = $rc !== 0 && str_contains(Artisan::output(), 'Identity upgrade verification failed');
    } catch (RuntimeException $exception) {
        $denied = str_contains($exception->getMessage(), 'Identity upgrade verification failed');
    }
    $store = DB::table('moontrail_version_store')->where('id', 1)->first();
    $state = DB::table('moontrail_identity_upgrades')->where('scope', 'core')->first();
    check($denied && (int) $store->ready === 0 && $store->epoch === $proof['prior_epoch'] && $state->phase === 'prepared', 'Changed frozen restore unexpectedly reactivated.');
    evidence('changed-interrupt', ['denied' => true, 'ready' => false, 'unchanged_epoch' => true]);
    echo "PASS changed interrupted copy remains frozen\n";
    exit;
}

if ($mode === 'upgraded' || $mode === 'normal-upgraded') {
    $before = readEvidence('old-state');
    $columns = $before['columns'];
    unset($columns['migrations']);
    $expected = $before['tables'];
    $oldMigrations = $expected['migrations']['rows'];
    unset($expected['migrations']);
    check(rowEvidence($columns) === $expected, 'Old logical rows changed during additive migration.');
    $inventory = tableInventory();

    foreach ($before['inventory'] as $table => $count) {
        if ($table !== 'migrations') {
            check(($inventory[$table] ?? null) === $count, 'Old table inventory changed during additive migration.');
        }
    }

    if ($backend === 'spatie') {
        check(activityKeyTypes($activityTable) === $before['activity_identity_types'], 'Host-owned stock Spatie identity key types changed.');
    } else {
        foreach (activityKeyTypes($activityTable) as $type) {
            check(str_contains(mb_strtolower($type), 'char'), 'Native identity key type not widened.');
        }
    }
    $actualMigrations = rowEvidence(['migrations' => $before['columns']['migrations']])['migrations']['rows'];
    $newMigrationNames = DB::table('migrations')->whereNotIn('id', array_keys($oldMigrations))->orderBy('id')->pluck('migration')->all();
    // 000007 is intentionally not registered by the accepted current
    // MigrationPaths catalog; it is a historical combined external mutation.
    $expectedMigrations = ['2026_12_31_000005_create_version_ledger', '2026_12_31_000006_create_rollback_consumptions', '2026_12_31_000008_widen_version_identity_keys'];

    if ($backend === 'database') {
        $expectedMigrations[] = '2026_12_31_000009_widen_native_activity_identity_keys';
        $expectedMigrations[] = '2026_12_31_000010_prepare_native_activity_provenance';
    }
    $expectedMigrations[] = '2026_12_31_000011_preserve_spent_activity_claims';
    check($newMigrationNames === $expectedMigrations, 'Unexpected actual migration order or obsolete combined migration.');

    foreach ($oldMigrations as $id => $hash) {
        check(($actualMigrations[$id] ?? null) === $hash, 'Old migration marker modified.');
    }
    check(hostHashes() === $before['host'], 'Old host source/config/migration inventory modified.');
    $known = DB::table('moontrail_version_ledger')->where('subject_type', 'upgrade-subject')->first();
    $unknown = DB::table('moontrail_version_ledger')->where('subject_type', 'upgrade-unattested')->first();
    $marker = DB::table('moontrail_version_store')->where('id', 1)->first();
    check($known?->subject_class === UpgradeSubject::class && ! $known->retired && (int) $known->high_water === 4
        && $unknown?->subject_class === null && (bool) $unknown->retired, 'Legacy owner mapping/quarantine incorrect.');
    check((int) $marker->ready === 1, 'Upgraded store not ready.');

    if ($mode === 'upgraded') {
        $interruption = readEvidence('interrupt');
        check($marker->store_uuid === $interruption['store_uuid'] && $marker->epoch !== $interruption['prior_epoch'], 'Unchanged frozen migration did not resume.');
    }
    authenticate();
    $subject = UpgradeSubject::query()->findOrFail(1);
    check($subject->currentVersionNumber() === 4 && $subject->versions()->count() === 4, 'Attested historical ordinals not preserved.');
    $types = array_column(Schema::getColumns('model_versions'), 'type_name', 'name');
    check(str_contains(mb_strtolower((string) ($types['versionable_id'] ?? '')), 'char'), 'Candidate morph key not widened.');

    foreach ($subject->versions()->get() as $oldVersion) {
        check($oldVersion->activity === null && (new ActivityProvenance)->status($oldVersion) === ActivityWriteStatus::LegacyUnverified, 'Old association incorrectly upgraded to verified proof.');
    }
    $legacy = $subject->versions()->where('version', 2)->firstOrFail();
    check($legacy->activity === null && (new ActivityProvenance)->status($legacy) === ActivityWriteStatus::LegacyUnverified, 'Old association incorrectly upgraded to verified proof.');
    $rollback = app(ConfirmedRollbackContract::class);
    $denied = false;

    try {
        $rollback->issue($legacy->id, $subject, 'synthetic-upgrade-context');
    } catch (AuthorizationException|RollbackConflictException) {
        $denied = true;
    }
    check($denied, 'Unverified legacy rollback accepted.');
    $denied = false;

    try {
        app(ActivityController::class)->versionDiff($legacy->id);
    } catch (HttpException $exception) {
        $denied = $exception->getStatusCode() === 404;
    }
    check($denied, 'Unverified legacy version diff rebound to activity.');
    $changes = app(VersionManagerContract::class)->diffWithCurrent($legacy, $subject);
    check(! str_contains((string) json_encode($changes), 'Q1D_SYNTHETIC_'), 'Legacy snapshot secret exposed by concrete diff.');
    $activityDiff = app(ActivityController::class)->diff($legacy->activity_id);
    check(! str_contains($activityDiff->getContent(), 'Q1D_SYNTHETIC_'), 'Legacy direct activity diff exposed secret.');
    evidence($mode === 'normal-upgraded' ? 'normal-upgrade' : 'upgrade', ['migration_order' => $newMigrationNames, 'ordinary_uninterrupted' => $mode === 'normal-upgraded', 'old_rows_preserved' => true, 'old_host_preserved' => true, 'old_migrations_preserved' => true, 'legacy_high_water' => 4, 'unattested_quarantined' => true, 'legacy_rollback_denied' => true, 'legacy_diff_clean' => true, 'resumed' => $mode === 'upgraded', 'new_identity_type' => $types['versionable_id'], 'store_uuid' => $marker->store_uuid, 'epoch' => $marker->epoch]);
    echo "PASS actual additive upgrade, preserved old rows, explicit adoption/quarantine and legacy privacy\n";
    exit;
}

if ($mode === 'new-first') {
    authenticate();
    $subject = UpgradeSubject::query()->findOrFail(1);
    Carbon::setTestNow(now()->subDays(100));
    $subject->update(['name' => 'Candidate-before', 'amount' => '20.50', 'metadata' => ['visible' => 'candidate-before', 'token' => 'Q1D_SYNTHETIC_CURRENT_PRIVATE']]);
    Carbon::setTestNow();
    $first = $subject->latestVersion()->firstOrFail();
    check($first->version === 5 && $first->activity !== null, 'First new version did not continue historical sequence with verified activity.');
    check(! str_contains((string) json_encode($first->snapshot), 'Q1D_SYNTHETIC_') && ! str_contains((string) json_encode($first->activity->properties), 'Q1D_SYNTHETIC_'), 'New activity/snapshot leaked nested secret.');
    $store = new VersionStore;
    evidence('stale-manifest', $store->restoreManifest(DB::connection()));
    evidence('stale-state', fixtureState($activityTable));
    evidence('first-new', ['version' => 5, 'version_id' => $first->id, 'activity_id' => $first->activity_id, 'verified' => true, 'raw_clean' => true]);
    echo "PASS first new actual tracked append and stale manifest checkpoint\n";
    exit;
}

if ($mode === 'new-finish') {
    authenticate();
    $subject = UpgradeSubject::query()->findOrFail(1);
    $first = $subject->latestVersion()->firstOrFail();
    $subject->update(['name' => 'Candidate-after', 'amount' => '21.75', 'metadata' => ['visible' => 'candidate-after', 'token' => 'Q1D_SYNTHETIC_NEW_CURRENT_PRIVATE']]);
    $next = $subject->latestVersion()->firstOrFail();
    check($next->version === 6 && $next->activity !== null, 'Second new tracked write lacks proof.');
    check(! str_contains((string) json_encode($next->snapshot), 'Q1D_SYNTHETIC_') && ! str_contains((string) json_encode($next->activity->properties), 'Q1D_SYNTHETIC_'), 'Second new tracked payload leaked secret.');
    $contract = app(ConfirmedRollbackContract::class);
    $token = $contract->issue($first->id, $subject, 'synthetic-upgrade-context');
    $contract->confirm($first->id, $token, $subject, 'synthetic-upgrade-context');
    $subject->refresh();
    $latest = $subject->latestVersion()->firstOrFail();
    check($subject->name === 'Candidate-before' && $subject->metadata['token'] === 'Q1D_SYNTHETIC_NEW_CURRENT_PRIVATE'
        && $latest->version === 7 && $latest->is_rollback && $latest->rollback_to_version === 5 && $latest->activity === null, 'New confirmed rollback did not preserve protected state or exact sequence.');
    check(! str_contains((string) json_encode($latest->snapshot), 'Q1D_SYNTHETIC_'), 'Rollback snapshot leaked protected field.');
    $replayed = false;

    try {
        $contract->confirm($first->id, $token, $subject, 'synthetic-upgrade-context');
    } catch (RollbackConflictException) {
        $replayed = true;
    }
    check($replayed && $subject->currentVersionNumber() === 7 && DB::table('moontrail_rollback_consumptions')->count() === 1, 'Consumed confirmation replay changed state.');
    // Capture valid token before restore; only the private disposable fixture
    // keeps it, never copy it to evidence or logs.
    file_put_contents('/work/pre-restore-token', $contract->issue($next->id, $subject, 'synthetic-upgrade-context'));
    chmod('/work/pre-restore-token', 0600);
    $activity = $first->activity;
    $raw = $activity->getRawOriginal();
    $proof = $first->getAttribute('activity_provenance');
    file_put_contents('/work/pruned-proof.private.json', json_encode(['raw' => $raw, 'proof' => $proof, 'version_id' => $first->id], JSON_THROW_ON_ERROR));
    chmod('/work/pruned-proof.private.json', 0600);
    $beforePrune = (new VersionStore)->restoreManifest(DB::connection());
    evidence('before-prune-manifest', $beforePrune);
    echo "PASS actual confirmed rollback and retained protected state\n";
    exit;
}

if ($mode === 'new-after-prune') {
    $subject = UpgradeSubject::query()->findOrFail(1);
    $first = readEvidence('first-new');
    $store = new VersionStore;
    $latest = $store->restoreManifest(DB::connection());
    $previous = readEvidence('before-prune-manifest');
    check(! DB::table($activityTable)->where('id', $first['activity_id'])->exists() && $subject->currentVersionNumber() === 7
        && $latest['ledgers'] === $previous['ledgers'] && $latest['activity_claims'] !== $previous['activity_claims'], 'Actual retained claim digest missing after activity payload prune.');
    evidence('latest-state', fixtureState($activityTable) + ['manifest' => $latest]);
    evidence('latest-manifest', $latest);
    echo "PASS actual activity retention and permanent claim digest\n";
    exit;
}

if ($mode === 'stale-restore') {
    $store = new VersionStore;
    assertRestored(readEvidence('stale-state'));
    $actual = $store->restoreManifest(DB::connection());
    $stale = readEvidence('stale-manifest');
    $latest = readEvidence('latest-manifest');
    check($actual === $stale && $stale !== $latest, 'Stale backup did not restore actual prior checkpoint.');
    $denied = false;

    try {
        $store->rotateRestoredEpoch(DB::connection(), $latest);
    } catch (RuntimeException $exception) {
        $denied = str_contains($exception->getMessage(), 'Backup version manifest mismatch');
    }
    check($denied && $store->restoreManifest(DB::connection()) === $stale, 'Stale backup against independently latest manifest not rejected.');
    evidence('stale-restore', ['denied' => true, 'epoch_unchanged' => true]);
    exit;
}

if ($mode === 'latest-restore') {
    $latest = readEvidence('latest-state');
    $store = new VersionStore;
    assertRestored($latest);
    check($store->restoreManifest(DB::connection()) === $latest['manifest'], 'Latest restored manifest mismatch.');
    $epoch = $store->rotateRestoredEpoch(DB::connection(), $latest['manifest']);
    check($epoch !== $latest['manifest']['epoch'], 'Restore epoch did not rotate.');
    authenticate();
    $subject = UpgradeSubject::query()->findOrFail(1);
    $target = $subject->versions()->where('version', 6)->firstOrFail();
    $denied = false;

    try {
        app(ConfirmedRollbackContract::class)->confirm($target->id, file_get_contents('/work/pre-restore-token'), $subject, 'synthetic-upgrade-context');
    } catch (RollbackConflictException) {
        $denied = true;
    }
    check($denied && $subject->currentVersionNumber() === 7 && DB::table('moontrail_rollback_consumptions')->count() === 1, 'Old confirmation survived epoch rotation.');
    $pruned = readEvidence('pruned-proof.private');
    $raw = $pruned['raw'];
    $proof = $pruned['proof'];
    unset($proof['binding']);
    check((bool) DB::table('moontrail_activity_claims')->where('correlation', $raw['moontrail_correlation'])->value('retired'), 'Restored spent receipt not retired.');
    $claimsBefore = $store->restoreManifest(DB::connection())['activity_claims'];
    $raw['moontrail_version_binding'] = null;
    DB::table($activityTable)->insert($raw);
    $class = $backend === 'database' ? MoonTrailActivity::class : Activity::class;
    $reinserted = $class::query()->findOrFail($raw['id']);
    $result = (new ActivityProvenance)->result($subject, 'updated', $raw['log_name'], $reinserted, $raw['moontrail_correlation']);
    check($result->status === ActivityWriteStatus::Recorded && normalized($result->metadata()) === normalized($proof), 'Reinserted exact pre-binding evidence could not be established.');
    $denied = false;

    try {
        app(VersionManagerContract::class)->recordObservedVersion($subject, 'updated', $result);
    } catch (RuntimeException $exception) {
        $denied = $exception->getMessage() === 'Owned activity correlation has already been spent or is unavailable.';
    }
    check($denied && $subject->currentVersionNumber() === 7 && $store->restoreManifest(DB::connection())['activity_claims'] === $claimsBefore, 'Restored retired correlation was reused or unrelated failure occurred.');
    DB::table($activityTable)->where('id', $raw['id'])->delete();
    $subject->update(['name' => 'Restored-candidate-runtime']);
    check($subject->currentVersionNumber() === 8 && $subject->latestVersion()->firstOrFail()->activity !== null, 'Restored candidate failed new exact tracked write.');
    $fresh = UpgradeSubject::query()->create(['name' => 'New after complete restore', 'amount' => '31.25', 'metadata' => ['visible' => 'new', 'token' => 'Q1D_SYNTHETIC_FRESH_PRIVATE']]);
    check((int) $fresh->getKey() === 2 && $fresh->currentVersionNumber() === 1 && $fresh->latestVersion()->firstOrFail()->activity !== null, 'Fresh restored subject identity/write failed.');
    evidence('latest-restore', ['verified' => true, 'new_subject_id' => 2, 'new_subject_version' => 1, 'epoch_rotated' => true, 'old_confirmation_denied' => true, 'retired_correlation_denied' => true, 'restored_version' => 8]);
    echo "PASS complete candidate restore and exact immutable epoch/claim controls\n";
    exit;
}

throw new RuntimeException('Unexpected fixture phase.');
