<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Contracts;

use Illuminate\Database\Eloquent\Model;

/** User-facing capability, distinct from the trusted legacy three-parameter strategy. */
interface ConfirmedRollbackContract
{
    public function issue(int $versionId, ?Model $subject = null, ?string $trustedContext = null): string;

    public function confirm(int $versionId, string $confirmation, ?Model $subject = null, ?string $trustedContext = null): Model;
}
