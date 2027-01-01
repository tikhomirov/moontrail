<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Contracts\ActivityQueryUiContract;
use MoonShine\MoonTrail\Contracts\ModelBackedActivityQueryContract;
use MoonShine\MoonTrail\Contracts\ModelBackedActivityRecordContract;
use MoonShine\MoonTrail\Support\ActivityLogFilterData;
use MoonShine\MoonTrail\Support\ActivityLogQuery;
use MoonShine\MoonTrail\Tests\Fixtures\TestAlternateCustomActivity;
use MoonShine\MoonTrail\Tests\Fixtures\TestCustomActivity;
use MoonShine\MoonTrail\Tests\Fixtures\TestSoftDeletedCustomActivity;

beforeEach(function (): void {
    Schema::dropIfExists('custom_activity_logs');
    Schema::create('custom_activity_logs', static function (Blueprint $table): void {
        $table->id();
        $table->string('log_name')->nullable();
        $table->string('subject_type')->nullable();
        $table->unsignedBigInteger('subject_id')->nullable();
        $table->string('event');
        $table->json('properties')->nullable();
        $table->string('causer_type')->nullable();
        $table->unsignedBigInteger('causer_id')->nullable();
        $table->text('description')->nullable();
        $table->timestamp('created_at')->nullable();
        $table->softDeletes();
    });

    config()->set('moontrail.activity_logger', 'custom');
    restartMoonTrailRuntimeFixture();
    config()->set('moontrail.activity_model', TestCustomActivity::class);
    config()->set('moontrail.pruning.retention_days', 5);

    $query = new class implements ActivityQueryUiContract, ModelBackedActivityQueryContract
    {
        public int $modelClassCalls = 0;

        public string $activityModel = TestCustomActivity::class;

        public function paginate(array $filters): LengthAwarePaginator
        {
            $filterData = ActivityLogFilterData::fromArray($filters);

            return (new ActivityLogQuery)
                ->apply(TestCustomActivity::query(), $filterData)
                ->latest('id')
                ->paginate(20);
        }

        public function find(int|string $id): ?ModelBackedActivityRecordContract
        {
            $record = TestCustomActivity::query()->find($id);

            return $record instanceof TestCustomActivity ? $record : null;
        }

        public function stats(): array
        {
            return ['total' => 0, 'created' => 0, 'updated' => 0, 'deleted' => 0, 'other' => 0];
        }

        public function modelClass(): string
        {
            $this->modelClassCalls++;

            return $this->activityModel;
        }

        public function distinctValues(string $column, ?string $logName = null): array
        {
            return [];
        }
    };

    app()->instance(ActivityQueryContract::class, $query);
    app()->instance(ActivityQueryUiContract::class, $query);
    app()->instance(ModelBackedActivityQueryContract::class, $query);
});

it('uses pruning retention_days config when --days is omitted in custom mode', function (): void {
    TestCustomActivity::query()->create([
        'log_name'     => 'custom',
        'subject_type' => 'App\\Models\\Post',
        'subject_id'   => 1,
        'event'        => 'updated',
        'properties'   => ['old' => [], 'attributes' => []],
        'description'  => 'old',
        'created_at'   => now()->subDays(10),
    ]);

    TestCustomActivity::query()->create([
        'log_name'     => 'custom',
        'subject_type' => 'App\\Models\\Post',
        'subject_id'   => 2,
        'event'        => 'updated',
        'properties'   => ['old' => [], 'attributes' => []],
        'description'  => 'new',
        'created_at'   => now()->subDays(1),
    ]);

    Artisan::call('moontrail:prune', ['--activity-only' => true]);

    $query = app(ActivityQueryContract::class);

    expect(TestCustomActivity::query()->count())->toBe(1)
        ->and(TestCustomActivity::query()->first()?->description)->toBe('new')
        ->and($query->modelClassCalls)->toBe(1);
});


it('respects host soft deletes and exact scoped custom retention', function (): void {
    config()->set('moontrail.activity_model', TestSoftDeletedCustomActivity::class);
    app(ActivityQueryContract::class)->activityModel = TestSoftDeletedCustomActivity::class;

    $create = static fn (array $attributes) => TestSoftDeletedCustomActivity::query()->create($attributes + [
        'log_name' => 'custom', 'subject_type' => 'Article', 'event' => 'updated', 'created_at' => now()->subDays(10),
    ]);
    $old = $create([]);
    $fresh = $create(['created_at' => now()->subDay()]);
    $other = $create(['subject_type' => 'Other']);
    $differentCase = $create(['subject_type' => 'article']);
    $excluded = $create(['log_name' => 'excluded']);
    $already = $create(['deleted_at' => now()->subDays(2)]);

    $this->artisan('moontrail:prune', ['--activity-only' => true, '--model' => 'Article'])->assertSuccessful();
    expect(TestSoftDeletedCustomActivity::withTrashed()->find($old->getKey())?->trashed())->toBeTrue()
        ->and(TestSoftDeletedCustomActivity::query()->find($fresh->getKey()))->not->toBeNull()
        ->and(TestSoftDeletedCustomActivity::query()->find($other->getKey()))->not->toBeNull()
        ->and(TestSoftDeletedCustomActivity::query()->find($differentCase->getKey()))->not->toBeNull()
        ->and(TestSoftDeletedCustomActivity::withoutGlobalScopes()->find($excluded->getKey())?->trashed())->toBeFalse()
        ->and(TestSoftDeletedCustomActivity::withTrashed()->find($already->getKey())?->getRawOriginal('deleted_at'))->toBe($already->getRawOriginal('deleted_at'));
    $deletedAt = TestSoftDeletedCustomActivity::onlyTrashed()->findOrFail($old->getKey())->getRawOriginal('deleted_at');
    $this->artisan('moontrail:prune', ['--activity-only' => true, '--model' => 'Article'])->assertSuccessful();
    expect(TestSoftDeletedCustomActivity::onlyTrashed()->findOrFail($old->getKey())->getRawOriginal('deleted_at'))->toBe($deletedAt)
        ->and(TestSoftDeletedCustomActivity::onlyTrashed()->count())->toBe(2)
        ->and(TestSoftDeletedCustomActivity::withoutGlobalScopes()->count())->toBe(6);
});

it('prunes unscoped custom age even with no physical subject_type column', function (): void {
    Schema::create('alternate_custom_activity_logs', static function (Blueprint $table): void {
        $table->id();
        $table->string('model_type');
        $table->timestamp('created_at');
    });
    config()->set('moontrail.activity_model', TestAlternateCustomActivity::class);
    app(ActivityQueryContract::class)->activityModel = TestAlternateCustomActivity::class;
    $old = TestAlternateCustomActivity::query()->create(['model_type' => 'Article', 'created_at' => now()->subDays(10)]);
    $fresh = TestAlternateCustomActivity::query()->create(['model_type' => 'Article', 'created_at' => now()->subDay()]);
    expect($old->subject_type)->toBe('Article');
    $this->artisan('moontrail:prune', ['--activity-only' => true, '--model' => 'Article'])->assertSuccessful();
    expect(TestAlternateCustomActivity::query()->count())->toBe(2);
    $this->artisan('moontrail:prune', ['--activity-only' => true])->assertSuccessful();
    expect(TestAlternateCustomActivity::query()->find($old->getKey()))->toBeNull()
        ->and(TestAlternateCustomActivity::query()->find($fresh->getKey()))->not->toBeNull();
});
