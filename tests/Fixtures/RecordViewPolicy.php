<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

final class RecordViewPolicy
{
    public function view(TestAdmin $user, Model $model): bool
    {
        return $user->exists && $model->exists;
    }
}
