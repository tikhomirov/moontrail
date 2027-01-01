<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Contracts\ActivityScopeProvider;

/** Explicit synthetic test-only host discovery provider. */
final class TestActivityScopeProvider implements ActivityScopeProvider
{
    public function subjects(Model $actor): iterable
    {
        foreach ([TestPost::class, TestAutoTrackedPost::class, TestAdmin::class] as $class) {
            foreach ($class::query()->get() as $model) {
                yield ['type' => $model->getMorphClass(), 'id' => $model->getKey()];
            }
        }
    }
}
