<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Traits\HasMoonTrailVersioning;

class UpgradeSubject extends Model
{
    use HasMoonTrailVersioning;

    protected $fillable = ['name', 'amount', 'metadata'];

    protected $casts = ['amount' => 'decimal:2', 'metadata' => 'array'];

    public function shouldMoonTrailLogActivity(): bool
    {
        return true;
    }
}
