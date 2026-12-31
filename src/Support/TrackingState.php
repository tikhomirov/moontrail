<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Connection;
use MoonShine\MoonTrail\Versioning\VersionIdentity;

/** @internal */
final class TrackingState
{
    public bool $global = false;

    /** @var array<string,array{connection:Connection,identity:VersionIdentity,origin:string,uuid:string}> */
    public array $subjects = [];
}
