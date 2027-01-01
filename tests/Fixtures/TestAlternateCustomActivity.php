<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

final class TestAlternateCustomActivity extends Model
{
    public $timestamps = false;

    protected $table = 'alternate_custom_activity_logs';

    protected $guarded = [];

    public function getSubjectTypeAttribute(): ?string
    {
        return $this->getRawOriginal('model_type');
    }
}
