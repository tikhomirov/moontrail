<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Traits\HasMoonTrail;

final class ConsumerSubject extends Model
{
    use HasMoonTrail;

    protected $fillable = ['name', 'amount', 'private_token'];

    protected $hidden = ['private_token'];

    protected $casts = ['amount' => 'decimal:2'];
}
