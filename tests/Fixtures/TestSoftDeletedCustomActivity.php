<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class TestSoftDeletedCustomActivity extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    protected $table = 'custom_activity_logs';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::addGlobalScope('host-log', static fn (Builder $query) => $query->where('log_name', '<>', 'excluded'));
    }
}
