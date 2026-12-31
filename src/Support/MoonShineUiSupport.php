<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Closure;
use Composer\InstalledVersions;
use MoonShine\Laravel\MoonShineAuth;
use Throwable;

final readonly class MoonShineUiSupport
{
    public const REQUIREMENT_MESSAGE = 'MoonTrail MoonShine UI requires moonshine/moonshine ^4.18.2 or ^5.0. Upgrade MoonShine or select headless UI.';

    /** @param (Closure(): ?string)|null $installedVersion Trusted metadata resolver; defaults to Composer. */
    public function __construct(private ?Closure $installedVersion = null) {}

    public function available(): bool
    {
        try {
            $version = $this->installedVersion instanceof Closure
                ? ($this->installedVersion)()
                : InstalledVersions::getVersion('moonshine/moonshine');
        } catch (Throwable) {
            return false;
        }

        // Composer exposes normalized four-component versions, including numeric
        // branch aliases. Unknown/replaced packages and arbitrary branch names do
        // not establish support. Development versions are not release evidence.
        if (! is_string($version) || ! preg_match('/^[45](?:\.\d{1,7}){3}(?:-(?:dev|alpha\d*|beta\d*|RC\d*|patch\d*))?$/iD', $version)) {
            return false;
        }

        $minimum = str_starts_with($version, '4.') ? '4.18.2.0' : '5.0.0.0';

        return version_compare($version, $minimum, '>=') && class_exists(MoonShineAuth::class);
    }
}
