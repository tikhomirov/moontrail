<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Contracts;

use Illuminate\Database\Eloquent\Model;

interface RollbackRulesProvider
{
    /** @return array<string,mixed>|null */
    public function rules(Model $subject): ?array;
}
