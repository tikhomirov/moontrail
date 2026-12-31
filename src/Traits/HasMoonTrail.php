<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Traits;

use Illuminate\Database\Eloquent\Model;

/**
 * Convenience trait that combines versioning and Spatie activity logging.
 *
 * Use HasMoonTrailVersioning alone if you don't need Spatie's LogsActivity.
 *
 * @mixin Model
 */
trait HasMoonTrail
{
    use HasMoonTrailActivity;
    use HasMoonTrailVersioning;
}
