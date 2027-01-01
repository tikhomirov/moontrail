<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Contracts\ActivityRecordContract;
use MoonShine\MoonTrail\Support\ActivityRuntime;
use MoonShine\MoonTrail\Versioning\VersionStore;

require '/work/app/vendor/autoload.php';
$app = require '/work/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
function requirePrune(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
$driver = $argv[1];
$backend = $argv[2];
$table = $backend === 'database' ? 'moontrail_activity_log' : 'activity_log';
requirePrune(DB::getDefaultConnection() === $driver && DB::connection()->getDriverName() === $driver
    && DB::connection()->getDatabaseName() === ($driver === 'sqlite' ? '/work/app/database/roundtrip.sqlite' : 'probe')
    && ($driver === 'sqlite' || DB::connection()->getConfig('host') === 'probe-db'), 'Refusing non-fixture database.');
requirePrune(app(ActivityRuntime::class)->resolvedDriver === $backend, 'Actual owned backend mismatch.');
$ownedDigest = static fn (): array => [
    hash('sha256', json_encode(DB::table($table)->orderBy('id')->get()->all(), JSON_THROW_ON_ERROR)),
    hash('sha256', json_encode(DB::table('model_versions')->orderBy('id')->get()->all(), JSON_THROW_ON_ERROR)),
    (new VersionStore)->restoreManifest(DB::connection()),
];
$before = $ownedDigest();

final class PhysicalSoftActivity extends Model
{
    use SoftDeletes;

    protected $table = 'custom_soft_activity';

    protected $guarded = [];

    protected static function booted(): void
    {
        self::addGlobalScope('host-log', static fn (Builder $query) => $query->where('log_name', '<>', 'excluded'));
    }
}
final class PhysicalAlternateActivity extends Model
{
    public $timestamps = false;

    protected $table = 'custom_alternate_activity';

    protected $guarded = [];

    public function getSubjectTypeAttribute(): ?string
    {
        return $this->getRawOriginal('model_type');
    }
}
Schema::create('custom_soft_activity', static function (Blueprint $table): void {
    $table->id();
    $table->string('subject_type');
    $table->string('log_name');
    $table->timestamps();
    $table->softDeletes();
});
Schema::create('custom_alternate_activity', static function (Blueprint $table): void {
    $table->id();
    $table->string('model_type');
    $table->timestamp('created_at');
});
$query = new class implements ActivityQueryContract
{
    public string $class = PhysicalSoftActivity::class;

    public function paginate(array $filters): LengthAwarePaginator
    {
        throw new LogicException('Not a discovery fixture.');
    }

    public function find(int|string $id): ?ActivityRecordContract
    {
        throw new LogicException('Not a discovery fixture.');
    }

    public function stats(): array
    {
        return [];
    }

    public function modelClass(): string
    {
        return $this->class;
    }

    public function distinctValues(string $column, ?string $logName = null): array
    {
        return [];
    }
};
config(['moontrail.activity_logger' => 'custom', 'moontrail.activity_model' => PhysicalSoftActivity::class, 'moontrail.pruning.retention_days' => 5]);
$app->forgetInstance(ActivityRuntime::class);
$app->instance(ActivityQueryContract::class, $query);
requirePrune(app(ActivityRuntime::class)->resolvedDriver === 'custom', 'Custom runtime did not resolve.');
$create = static fn (array $attributes) => PhysicalSoftActivity::query()->create($attributes + ['subject_type' => 'Article', 'log_name' => 'custom', 'created_at' => now()->subDays(10)]);
$old = $create([]);
$fresh = $create(['created_at' => now()->subDay()]);
$other = $create(['subject_type' => 'Other']);
$case = $create(['subject_type' => 'article']);
$excluded = $create(['log_name' => 'excluded']);
$already = $create(['deleted_at' => now()->subDays(2)]);
requirePrune(Artisan::call('moontrail:prune --activity-only --model=Article') === 0, 'Custom scoped command failed.');
$deleted = PhysicalSoftActivity::onlyTrashed()->findOrFail($old->getKey());
requirePrune($deleted->trashed() && PhysicalSoftActivity::query()->find($fresh->getKey()) !== null
    && PhysicalSoftActivity::query()->find($other->getKey()) !== null && PhysicalSoftActivity::query()->find($case->getKey()) !== null
    && ! PhysicalSoftActivity::withoutGlobalScopes()->findOrFail($excluded->getKey())->trashed()
    && PhysicalSoftActivity::onlyTrashed()->findOrFail($already->getKey())->getRawOriginal('deleted_at') === $already->getRawOriginal('deleted_at'), 'Custom soft delete or exact host scope incorrect.');
$deletedAt = $deleted->getRawOriginal('deleted_at');
requirePrune(Artisan::call('moontrail:prune --activity-only --model=Article') === 0
    && PhysicalSoftActivity::onlyTrashed()->findOrFail($old->getKey())->getRawOriginal('deleted_at') === $deletedAt
    && PhysicalSoftActivity::withoutGlobalScopes()->count() === 6 && PhysicalSoftActivity::onlyTrashed()->count() === 2, 'Repeated scoped prune changed physical rows.');
$query->class = PhysicalAlternateActivity::class;
$alternateOld = PhysicalAlternateActivity::query()->create(['model_type' => 'Article', 'created_at' => now()->subDays(10)]);
$alternateFresh = PhysicalAlternateActivity::query()->create(['model_type' => 'Article', 'created_at' => now()->subDay()]);
requirePrune($alternateOld->subject_type === 'Article' && Artisan::call('moontrail:prune --activity-only --model=Article') === 0
    && PhysicalAlternateActivity::query()->count() === 2, 'Scoped alternate storage must fail closed.');
requirePrune(Artisan::call('moontrail:prune --activity-only') === 0 && PhysicalAlternateActivity::query()->find($alternateOld->getKey()) === null
    && PhysicalAlternateActivity::query()->find($alternateFresh->getKey()) !== null, 'Unscoped alternate retention did not remove exactly old payload.');
requirePrune($ownedDigest() === $before, 'Custom retention changed owned records or receipts.');
file_put_contents('/work/custom-prune.json', json_encode(['soft_deleted' => true, 'exact_scope_preserved' => true, 'repeated_unchanged' => true, 'unscoped_alternate_pruned' => true, 'owned_unchanged' => true], JSON_THROW_ON_ERROR));
echo "PASS actual installed custom SoftDeletes, exact scope, alternate physical schema and immutable owned state\n";
