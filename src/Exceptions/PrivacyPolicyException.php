<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Exceptions;

use RuntimeException;

/** Fail closed without embedding configuration, attribute values or exception chains. */
final class PrivacyPolicyException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Audit privacy policy could not be applied safely.');
    }
}
