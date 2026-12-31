<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Contracts;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Provenance\ActivityWriteResult;

/** Optional capability of the package-owned native and stock-Spatie writers. */
interface ProvenanceActivityLoggerContract extends ActivityLoggerContract
{
    public function connection(): Connection;

    /** @param array<string,mixed> $data */
    public function write(Model $model, string $event, array $data = []): ActivityWriteResult;
}
