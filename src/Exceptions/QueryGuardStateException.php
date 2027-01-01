<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Exceptions;

use RuntimeException;

/** An unproven host transaction state must never degrade to another query. */
final class QueryGuardStateException extends RuntimeException {}
