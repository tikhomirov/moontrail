<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Provenance;

enum ActivityWriteStatus: string
{
    case Recorded = 'recorded';
    case NotRequested = 'not_requested';
    case Disabled = 'disabled';
    case Failed = 'failed';
    case ExternalUnverified = 'external_unverified';
    case LegacyUnverified = 'legacy_unverified';
}
