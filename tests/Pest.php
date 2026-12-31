<?php

declare(strict_types=1);

use MoonShine\MoonTrail\Contracts\ActivityLoggerContract;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Contracts\ActivityQueryUiContract;
use MoonShine\MoonTrail\Contracts\ModelBackedActivityQueryContract;
use MoonShine\MoonTrail\Support\ActivityRuntime;
use MoonShine\MoonTrail\Tests\LivewireAdapterTestCase;
use MoonShine\MoonTrail\Tests\TestCase;

uses(TestCase::class)->in('Unit', 'Feature');
uses(LivewireAdapterTestCase::class)->in('NoMoonShine');

/** Synthetic fixture only: emulate a new application runtime after changing boot configuration. */
function restartMoonTrailRuntimeFixture(): void
{
    foreach ([ActivityRuntime::class, ActivityLoggerContract::class, ActivityQueryContract::class, ActivityQueryUiContract::class, ModelBackedActivityQueryContract::class] as $binding) {
        app()->forgetInstance($binding);
    }
}
