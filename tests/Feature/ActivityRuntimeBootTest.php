<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Tests\Feature;

use MoonShine\MoonTrail\Activity\DatabaseActivityQuery;
use MoonShine\MoonTrail\Activity\NullActivityQuery;
use MoonShine\MoonTrail\Activity\SpatieActivityQuery;
use MoonShine\MoonTrail\Contracts\ActivityLoggerContract;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Logging\DatabaseActivityLogger;
use MoonShine\MoonTrail\Logging\NullActivityLogger;
use MoonShine\MoonTrail\Logging\SpatieActivityLogger;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Support\ActivityRuntime;
use MoonShine\MoonTrail\Tests\Fixtures\TestPost;
use MoonShine\MoonTrail\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;

final class ActivityRuntimeBootTest extends TestCase
{
    /** @return array<string,array{string,string,string}> */
    public static function drivers(): array
    {
        return [
            'database' => ['database', DatabaseActivityLogger::class, DatabaseActivityQuery::class],
            'spatie'   => ['spatie', SpatieActivityLogger::class, SpatieActivityQuery::class],
            'none'     => ['none', NullActivityLogger::class, NullActivityQuery::class],
            'auto'     => ['spatie', SpatieActivityLogger::class, SpatieActivityQuery::class],
        ];
    }

    #[DataProvider('drivers')]
    public function test_new_application_boot_uses_one_effective_runtime(string $driver, string $logger, string $query): void
    {
        // Testbench actually rebuilds the Laravel application, service providers and dispatcher per case.
        self::assertSame($driver, app(ActivityRuntime::class)->resolvedDriver);
        self::assertInstanceOf($logger, app(ActivityLoggerContract::class));
        self::assertInstanceOf($query, app(ActivityQueryContract::class));
        $post = TestPost::query()->create(['name' => 'boot fixture']);
        self::assertSame(1, $post->versions()->count());
        self::assertSame($driver === 'database' ? 1 : 0, MoonTrailActivity::query()->where('subject_type', $post->getMorphClass())->count());
        self::assertSame($driver === 'spatie' ? 1 : 0, Activity::query()->where('subject_type', $post->getMorphClass())->count());
        config(['moontrail.activity_logger' => $driver === 'none' ? 'database' : 'none']);
        $post->update(['name' => 'same boot']);
        self::assertSame($driver, app(ActivityRuntime::class)->resolvedDriver);
        self::assertSame(2, $post->versions()->count());
        self::assertSame($driver === 'database' ? 2 : 0, MoonTrailActivity::query()->where('subject_type', $post->getMorphClass())->count());
        self::assertSame($driver === 'spatie' ? 2 : 0, Activity::query()->where('subject_type', $post->getMorphClass())->count());
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('moontrail.activity_logger', $this->dataName());
    }
}
