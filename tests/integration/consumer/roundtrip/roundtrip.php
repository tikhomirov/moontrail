<?php

declare(strict_types=1);

use App\Models\UpgradeSubject;
use App\Models\User;
use Composer\InstalledVersions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use MoonShine\MoonTrail\Contracts\ConfirmedRollbackContract;
use MoonShine\MoonTrail\Events\ActivityLogged;
use MoonShine\MoonTrail\Events\ModelRolledBack;
use MoonShine\MoonTrail\Events\VersionCreated;
use MoonShine\MoonTrail\Exceptions\RollbackCancelledException;
use MoonShine\MoonTrail\Exceptions\RollbackConflictException;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Provenance\ActivityProvenance;
use MoonShine\MoonTrail\Provenance\ActivityWriteStatus;
use MoonShine\MoonTrail\Support\ActivityRuntime;
use MoonShine\MoonTrail\Support\FlexibleCache;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;
use MoonShine\MoonTrail\Versioning\VersionStore;

require '/work/app/vendor/autoload.php';
$app = require '/work/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
function requireRoundtrip(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
function proof(string $phase, array $result): void
{
    file_put_contents('/work/' . $phase . '.json', json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
}
function reject(callable $action, string $exceptionClass): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        if ($exception instanceof $exceptionClass) {
            return;
        }

        throw $exception;
    }

    throw new RuntimeException('Expected explicit rejection did not occur.');
}
function login(string $email = 'upgrade@example.test'): void
{
    Auth::guard('web')->setUser(User::query()->where('email', $email)->firstOrFail());
}
function state(UpgradeSubject $subject, string $activityTable): array
{
    $row = $subject->fresh()->getRawOriginal();
    $digest = static fn (string $table, string $key): string => hash('sha256', json_encode(DB::table($table)->orderBy($key)->get()->all(), JSON_THROW_ON_ERROR));

    return [
        'source'            => hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)),
        'version_count'     => ModelVersion::query()->count(),
        'versions'          => $digest('model_versions', 'id'),
        'activities'        => $digest($activityTable, 'id'),
        'activity_count'    => DB::table($activityTable)->count(),
        'consumptions'      => $digest('moontrail_rollback_consumptions', 'nonce_digest'),
        'consumption_count' => DB::table('moontrail_rollback_consumptions')->count(),
        'manifest'          => (new VersionStore)->restoreManifest(DB::connection()),
        'high_water'        => $subject->currentVersionNumber(),
    ];
}
function verified(ModelVersion $version, string $backend): void
{
    $activity = $version->activity;
    $proof = $version->getAttribute('activity_provenance');
    requireRoundtrip($activity !== null && (new ActivityProvenance)->status($version) === ActivityWriteStatus::Recorded
        && $proof['driver'] === $backend && $proof['correlation'] === $activity->getRawOriginal('moontrail_correlation')
        && $proof['binding'] === $activity->getRawOriginal('moontrail_version_binding')
        && $version->getRawOriginal('activity_correlation') === $proof['correlation'], 'Actual persisted owned activity proof mismatch.');
}
function privateClean(string $table): void
{
    $raw = json_encode([DB::table('model_versions')->pluck('snapshot'), DB::table($table)->pluck('properties')], JSON_THROW_ON_ERROR);
    requireRoundtrip(! str_contains($raw, 'Q1E_PRIVATE_'), 'Synthetic protected data persisted in audit or snapshots.');
}
$mode = $argv[1];
$driver = $argv[2];
$backend = $argv[3];
$table = $backend === 'database' ? 'moontrail_activity_log' : 'activity_log';
requireRoundtrip(DB::getDefaultConnection() === $driver && DB::connection()->getDriverName() === $driver
    && DB::connection()->getDatabaseName() === ($driver === 'sqlite' ? '/work/app/database/roundtrip.sqlite' : 'probe')
    && ($driver === 'sqlite' || DB::connection()->getConfig('host') === 'probe-db'), 'Refusing non-fixture database.');
requireRoundtrip(config('moontrail.ui_adapter') === 'headless' && app(ActivityRuntime::class)->resolvedDriver === $backend, 'Actual adapter/backend mismatch.');
$contract = app(ConfirmedRollbackContract::class);
$context = 'roundtrip-synthetic-context';

if ($mode === 'seed') {
    foreach (['upgrade@example.test', 'denied@example.test'] as $email) {
        User::query()->create(['name' => 'Synthetic actor', 'email' => $email, 'password' => Hash::make('synthetic-only')]);
    }
    login();
    requireRoundtrip(ModelVersion::query()->count() === 0 && DB::table($table)->count() === 0, 'Not fresh package storage.');
    Carbon::setTestNow(now()->subDays(120));
    $subject = UpgradeSubject::query()->create(['name' => 'Original', 'amount' => '12.50', 'metadata' => ['visible' => 'one', 'token' => 'Q1E_PRIVATE_ORIGINAL']]);
    Carbon::setTestNow();
    $first = $subject->latestVersion()->firstOrFail();
    verified($first, $backend);
    $subject->update(['name' => 'Second', 'amount' => '13.75', 'metadata' => ['visible' => 'two', 'token' => 'Q1E_PRIVATE_SECOND']]);
    $second = $subject->latestVersion()->firstOrFail();
    verified($second, $backend);
    $stale = $contract->issue($first->id, $subject, $context);
    $subject->update(['name' => 'Third', 'amount' => '14.25', 'metadata' => ['visible' => 'three', 'token' => 'Q1E_PRIVATE_CURRENT']]);
    $third = $subject->latestVersion()->firstOrFail();
    verified($third, $backend);
    requireRoundtrip($first->version === 1 && $second->version === 2 && $third->version === 3 && DB::table($table)->count() === 3, 'Fresh observed append did not produce exactly one pair per write.');
    $before = state($subject, $table);
    reject(static fn () => $contract->confirm($first->id, $stale, $subject, $context), RollbackConflictException::class);
    login('denied@example.test');
    reject(static fn () => $contract->issue($second->id, $subject, $context), AuthorizationException::class);
    reject(static fn () => app(RecordAuthorizationResolver::class)->version($second->id, $subject), AuthorizationException::class);
    login();
    $confirmation = $contract->issue($second->id, $subject, $context);
    config(['moontrail.rollback.require_rules' => true]);
    reject(static fn () => $contract->confirm($second->id, $confirmation, $subject, $context), ValidationException::class);
    config(['moontrail.rollback.require_rules' => false]);
    requireRoundtrip(state($subject, $table) === $before, 'Denied/stale/no-rules operation mutated ordinary state.');
    $confirmation = $contract->issue($second->id, $subject, $context);
    $contract->confirm($second->id, $confirmation, $subject, $context);
    $subject->refresh();
    $fourth = $subject->latestVersion()->firstOrFail();
    // JSON object order is not data semantics (MySQL stores token before visible).
    // Check exactly these two keys and both strict scalar values, not loose equality.
    $metadata = $subject->metadata;
    requireRoundtrip($subject->name === 'Second' && $subject->amount === '13.75' && count($metadata) === 2
        && ($metadata['visible'] ?? null) === 'two' && ($metadata['token'] ?? null) === 'Q1E_PRIVATE_CURRENT'
        && $fourth->version === 4 && $fourth->is_rollback && $fourth->rollback_to_version === 2 && $fourth->activity_id === null
        && (new ActivityProvenance)->status($fourth) === ActivityWriteStatus::NotRequested, 'Confirmed rollback did not preserve protected state or exact provenance.');
    $after = state($subject, $table);
    reject(static fn () => $contract->confirm($second->id, $confirmation, $subject, $context), RollbackConflictException::class);
    requireRoundtrip(state($subject, $table) === $after && $after['consumption_count'] === 1 && $after['activity_count'] === 3, 'Rollback replay or unexpected activity association.');
    privateClean($table);
    proof('fresh-roundtrip', ['first_activity' => $first->activity_id, 'first_version' => $first->id, 'first_correlation_digest' => hash('sha256', $first->activity_correlation), 'verified_pairs' => 3, 'rollback_version' => 4, 'metadata_object_keys' => array_keys($metadata), 'protected_unchanged' => true, 'stale_denied' => true, 'scope_denied' => true, 'no_rules_denied' => true, 'replay_denied' => true, 'raw_clean' => true, 'state' => $after]);
    echo "PASS actual fresh Eloquent append and immutable provenance, stale/denied/no-rule and confirmed protected rollback\n";
    exit;
}
login();
$subject = UpgradeSubject::query()->findOrFail(1);

if ($mode === 'invalid-prune') {
    config(['moontrail.pruning.retention_days' => 5]);
    $before = state($subject, $table);
    requireRoundtrip(ModelVersion::query()->where('created_at', '<', now()->subDays(5))->exists()
        && DB::table($table)->where('created_at', '<', now()->subDays(5))->exists(), 'Invalid-input proof needs aged records in both stores.');
    $invalidOptions = ['--days=365d', '--days', '--days=', '--days=5.5', '--days=1e1', '--days=9999999999999999999999', '--days=999999', '--model', '--model=', '--model=" "'];

    foreach ($invalidOptions as $option) {
        try {
            Artisan::call('moontrail:prune ' . $option);

            throw new LogicException('Invalid retention option unexpectedly completed.');
        } catch (RuntimeException $exception) {
            requireRoundtrip(str_contains($exception->getMessage(), str_starts_with($option, '--days') ? '--days' : '--model'), 'Unexpected retention rejection.');
        }
        requireRoundtrip(state($subject, $table) === $before, 'Invalid retention option mutated existing owned state.');
    }
    $clock = now();
    $maximum = $clock->copy()->setDate(1000, 1, 1)->startOfDay()->diff($clock->copy()->startOfDay())->days;
    requireRoundtrip(is_int($maximum) && Artisan::call('moontrail:prune', ['--days' => $maximum]) === 0
        && state($subject, $table) === $before, 'Oldest portable valid cutoff failed or changed current rows.');
    proof('invalid-prune', ['invalid_cases' => count($invalidOptions), 'owned_unchanged' => true, 'portable_cutoff_accepted' => true]);
    echo "PASS actual invalid CLI retention options rejected before either owned store changed\n";
    exit;
}

if ($mode === 'atomic-failure') {
    $before = state($subject, $table);
    $events = [];

    foreach ([VersionCreated::class, ActivityLogged::class, ModelRolledBack::class] as $event) {
        Event::listen($event, static function () use (&$events, $event): void {
            $events[] = $event;
        });
    }

    try {
        DB::transaction(static function () use ($subject): never {
            $subject->update(['name' => 'Outer synthetic rollback']);
            requireRoundtrip($subject->currentVersionNumber() === 5, 'Actual inner append missing.');

            throw new RuntimeException('Synthetic owner transaction abort.');
        });
    } catch (RuntimeException $exception) {
        requireRoundtrip($exception->getMessage() === 'Synthetic owner transaction abort.', 'Unexpected outer transaction exception.');
    }
    $subject->refresh();
    requireRoundtrip(state($subject, $table) === $before && $events === [], 'Outer host rollback leaked data/claim/notification.');
    $target = $subject->versions()->where('version', 3)->firstOrFail();
    $token = $contract->issue($target->id, $subject, $context);
    ModelVersion::creating(static fn (): bool => false);
    reject(static fn () => $contract->confirm($target->id, $token, $subject, $context), RollbackConflictException::class);
    requireRoundtrip(state($subject, $table) === $before && $events === [], 'Vetoed rollback mutated source/sequence/claim/receipt/notification.');
    UpgradeSubject::saving(static fn (): bool => false);
    reject(static fn () => $contract->confirm($target->id, $token, $subject, $context), RollbackCancelledException::class);
    requireRoundtrip(state($subject, $table) === $before && $events === [], 'Vetoed source save mutated source/sequence/claim/receipt/notification.');
    proof('atomic-failure', ['host_abort_unchanged' => true, 'version_veto_unchanged' => true, 'save_veto_unchanged' => true, 'post_commit_events' => count($events), 'state' => $before]);
    echo "PASS real outer database rollback and failed version persistence atomically preserve state\n";
    exit;
}

if ($mode === 'after-prune') {
    $before = json_decode(file_get_contents('/work/fresh-roundtrip.json'), true, flags: JSON_THROW_ON_ERROR);
    $old = $before['state'];
    $afterPrune = state($subject, $table);
    requireRoundtrip(! ModelVersion::query()->whereKey($before['first_version'])->exists() && ! DB::table($table)->where('id', $before['first_activity'])->exists()
        && $afterPrune['high_water'] === 4 && $afterPrune['version_count'] === 3 && $afterPrune['activity_count'] === 2
        && $afterPrune['manifest']['ledgers'] === $old['manifest']['ledgers'] && $afterPrune['manifest']['activity_claims'] !== $old['manifest']['activity_claims'], 'Actual retention did not preserve high water and retire exact spent claim.');
    $claims = DB::table('moontrail_activity_claims')->get();
    requireRoundtrip($claims->contains(static fn ($row): bool => hash('sha256', $row->correlation) === $before['first_correlation_digest'] && (bool) $row->retired), 'Retired actual correlation missing after both payloads pruned.');
    $subject->update(['name' => 'After retention', 'amount' => '21.25']);
    $latest = $subject->latestVersion()->firstOrFail();
    verified($latest, $backend);
    requireRoundtrip($latest->version === 5 && $subject->fresh()->metadata['token'] === 'Q1E_PRIVATE_CURRENT', 'Restart after retention reused ordinal or changed protected source.');
    privateClean($table);
    proof('retention-restart', ['retired_claim' => true, 'old_payloads_pruned' => true, 'verified_new_version' => 5, 'protected_preserved' => true, 'raw_clean' => true, 'state' => state($subject, $table), 'runtime' => ['php' => PHP_VERSION, 'laravel' => InstalledVersions::getPrettyVersion('laravel/framework'), 'database' => DB::connection()->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION), 'spatie' => InstalledVersions::isInstalled('spatie/laravel-activitylog') ? InstalledVersions::getPrettyVersion('spatie/laravel-activitylog') : null, 'lock_sha256' => hash_file('sha256', '/work/app/composer.lock')]]);
    echo "PASS real activity and version retention, spent claim and monotonic new verified append after restart\n";
    exit;
}

if ($mode === 'redis-app') {
    requireRoundtrip(Cache::getStore() instanceof RedisStore && config('database.redis.default.host') === 'probe-redis', 'Actual application cache not isolated real Redis.');
    $redis = app('redis')->connection();
    $value = FlexibleCache::rememberWithLock('installed-live-app', 30, 60, static function () use ($redis): int {
        $redis->incr('installed-live-app-computations');

        return 42;
    });
    requireRoundtrip($value === 42 && (int) $redis->get('installed-live-app-computations') === 1, 'Installed application real cache did not retain a single computation.');
    $info = $redis->info('server');
    proof('redis-app', ['value' => $value, 'computations' => 1, 'redis' => $info['redis_version'] ?? null, 'phpredis' => phpversion('redis')]);
    echo "PASS installed Laravel actual Redis cache and cross-process reuse\n";
    exit;
}

throw new RuntimeException('Unknown roundtrip phase.');
