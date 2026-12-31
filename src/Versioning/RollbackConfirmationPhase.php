<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Versioning;

/** Internal ordered checks for the confirmed mutation capability. */
enum RollbackConfirmationPhase
{
    case BeforeVeto;
    case ResolveRules;
    case Consume;
}
