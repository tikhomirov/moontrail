<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use MoonShine\MoonTrail\Versioning\VersionManager;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    config()->set('moontrail.versioning.enabled', false);
});

it('prunes model versions older than given days', function (): void {
    $post = TestPost::query()->create(['name' => 'Old Post']);
    $manager = app(VersionManager::class);

    $version = $manager->createVersion($post, 'created');

    ModelVersion::query()
        ->where('id', $version->id)
        ->update(['created_at' => now()->subDays(100)]);

    expect(ModelVersion::query()->count())->toBe(1);

    $this->artisan('moontrail:prune', ['--days' => 90, '--versions-only' => true]);

    expect(ModelVersion::query()->count())->toBe(0);
});

it('keeps model versions newer than given days', function (): void {
    $post = TestPost::query()->create(['name' => 'New Post']);
    $manager = app(VersionManager::class);

    $manager->createVersion($post, 'created');

    $this->artisan('moontrail:prune', ['--days' => 90, '--versions-only' => true]);

    expect(ModelVersion::query()->count())->toBe(1);
});

it('prunes activity log records older than given days', function (): void {
    $post = TestPost::query()->create(['name' => 'Post']);

    $activity = Activity::query()->create([
        'log_name'     => 'default',
        'description'  => 'created',
        'subject_type' => $post->getMorphClass(),
        'subject_id'   => $post->getKey(),
        'event'        => 'created',
        'properties'   => '{}',
        'created_at'   => now()->subDays(200),
        'updated_at'   => now()->subDays(200),
    ]);

    $countBefore = Activity::query()
        ->where('subject_type', $post->getMorphClass())
        ->where('created_at', '<', now()->subDays(90))
        ->count();

    expect($countBefore)->toBe(1);

    $this->artisan('moontrail:prune', ['--days' => 90, '--activity-only' => true]);

    $countAfter = Activity::query()
        ->where('subject_type', $post->getMorphClass())
        ->where('created_at', '<', now()->subDays(90))
        ->count();

    expect($countAfter)->toBe(0);
});

it('does not prune versions for a different model class when --model is given', function (): void {
    $post = TestPost::query()->create(['name' => 'Test']);
    $manager = app(VersionManager::class);

    $version = $manager->createVersion($post, 'created');

    ModelVersion::query()
        ->where('id', $version->id)
        ->update(['created_at' => now()->subDays(200)]);

    $this->artisan('moontrail:prune', [
        '--days'          => 90,
        '--model'         => 'SomeOtherModel',
        '--versions-only' => true,
    ]);

    expect(ModelVersion::query()->count())->toBe(1);
});

it('fails fast when mutually exclusive prune flags are provided', function (): void {
    expect(fn () => $this->artisan('moontrail:prune', [
        '--versions-only' => true,
        '--activity-only' => true,
    ]))->toThrow(RuntimeException::class, 'mutually exclusive');
});

it('fails fast when --days is zero or negative', function (): void {
    expect(fn () => $this->artisan('moontrail:prune', [
        '--days'          => 0,
        '--versions-only' => true,
    ]))->toThrow(RuntimeException::class, '--days must be a positive integer');

    expect(fn () => $this->artisan('moontrail:prune', [
        '--days'          => -5,
        '--versions-only' => true,
    ]))->toThrow(RuntimeException::class, '--days must be a positive integer');
});

it('writes structured prune summary log', function (): void {
    Log::spy();

    $this->artisan('moontrail:prune', ['--days' => 30, '--versions-only' => true])
        ->assertSuccessful();

    Log::shouldHaveReceived('info')->withArgs(
        static fn (string $message, array $context): bool => $message === 'MoonTrail: prune_summary'
            && isset($context['days'], $context['versions_only'], $context['activity_only']),
    );
});

it('rejects invalid explicit retention days before either owned table is changed', function (mixed $input, bool $stringInput): void {
    config()->set('moontrail.pruning.retention_days', 5);
    $post = TestPost::query()->create(['name' => 'Aged record']);
    $version = app(VersionManager::class)->createVersion($post, 'created');
    ModelVersion::query()->whereKey($version->getKey())->update(['created_at' => now()->subDays(10)]);
    $activity = Activity::query()->create([
        'log_name'   => 'default', 'description' => 'aged', 'subject_type' => $post->getMorphClass(),
        'subject_id' => $post->getKey(), 'event' => 'created', 'properties' => [],
        'created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10),
    ]);
    $caught = null;

    try {
        if ($stringInput) {
            Artisan::call('moontrail:prune ' . $input);
        } else {
            Artisan::call('moontrail:prune', ['--days' => $input]);
        }
    } catch (RuntimeException $exception) {
        $caught = $exception;
    }
    expect(ModelVersion::query()->whereKey($version->getKey())->exists())->toBeTrue()
        ->and(Activity::query()->whereKey($activity->getKey())->exists())->toBeTrue()
        ->and($caught)->toBeInstanceOf(RuntimeException::class)
        ->and($caught?->getMessage())->toContain('--days');
})->with([
    'suffix'              => ['--days=365d', true],
    'CLI missing'         => ['--days', true],
    'CLI empty'           => ['--days=', true],
    'explicit array null' => [null, false],
    'array empty'         => ['', false],
    'array float'         => [5.5, false],
    'fraction'            => ['5.5', false],
    'exponent'            => ['1e1', false],
    'boolean'             => [true, false],
    'overflow'            => ['9999999999999999999999', false],
    'integer max'         => [(string) PHP_INT_MAX, false],
    'whitespace'          => [' 5', false],
    'zero'                => ['000', false],
    'negative'            => ['-5', false],
    'calendar overflow'   => ['999999', false],
]);

it('accepts explicit decimal integer days and rejects only invalid values', function (mixed $input, bool $stringInput): void {
    config()->set('moontrail.pruning.retention_days', 90);
    $post = TestPost::query()->create(['name' => 'Aged record']);
    $version = app(VersionManager::class)->createVersion($post, 'created');
    ModelVersion::query()->whereKey($version->getKey())->update(['created_at' => now()->subDays(10)]);

    if ($stringInput) {
        $result = Artisan::call('moontrail:prune ' . $input);
    } else {
        $result = Artisan::call('moontrail:prune', ['--days' => $input]);
    }
    expect($result)->toBe(0)->and(ModelVersion::query()->whereKey($version->getKey())->exists())->toBeFalse();
})->with([
    'CLI decimal'        => ['--days=5', true],
    'CLI leading zeros'  => ['--days=005', true],
    'array numeric text' => ['5', false],
    'array int'          => [5, false],
]);

it('accepts the precise oldest portable calendar cutoff and rejects one day beyond', function (): void {
    $this->travelTo(now()->setDate(2027, 1, 1)->setTime(12, 0));
    $now = now();
    $maximum = $now->copy()->setDate(1000, 1, 1)->startOfDay()->diff($now->copy()->startOfDay())->days;
    expect($maximum)->toBeInt();
    $this->artisan('moontrail:prune', ['--days' => $maximum, '--versions-only' => true])->assertSuccessful();
    expect(fn () => Artisan::call('moontrail:prune', ['--days' => $maximum + 1]))->toThrow(RuntimeException::class, '--days');
});

it('rejects invalid explicit model scope before pruning either owned table', function (mixed $input, bool $stringInput): void {
    config()->set('moontrail.pruning.retention_days', 5);
    $post = TestPost::query()->create(['name' => 'Aged record']);
    $version = app(VersionManager::class)->createVersion($post, 'created');
    ModelVersion::query()->whereKey($version->getKey())->update(['created_at' => now()->subDays(10)]);
    $activity = Activity::query()->create([
        'log_name'   => 'default', 'description' => 'aged', 'subject_type' => $post->getMorphClass(),
        'subject_id' => $post->getKey(), 'event' => 'created', 'properties' => [],
        'created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10),
    ]);
    $caught = null;

    try {
        if ($stringInput) {
            Artisan::call('moontrail:prune ' . $input);
        } else {
            Artisan::call('moontrail:prune', ['--model' => $input]);
        }
    } catch (RuntimeException $exception) {
        $caught = $exception;
    }
    expect(ModelVersion::query()->whereKey($version->getKey())->exists())->toBeTrue()
        ->and(Activity::query()->whereKey($activity->getKey())->exists())->toBeTrue()
        ->and($caught)->toBeInstanceOf(RuntimeException::class)
        ->and($caught?->getMessage())->toContain('--model');
})->with([
    'CLI missing'      => ['--model', true],
    'CLI empty'        => ['--model=', true],
    'array null'       => [null, false],
    'array empty'      => ['', false],
    'array whitespace' => [" \t", false],
    'array NUL'        => ["Article\0", false],
    'array numeric'    => [5, false],
    'array boolean'    => [true, false],
    'array scope'      => [['Article'], false],
]);
