<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Relations\VerifiedLatestVersion;
use MoonShine\MoonTrail\Relations\VerifiedVersionMany;
use MoonShine\MoonTrail\Support\ObserverRegistrar;

/**
 * Provides versioning capabilities (versions relation, excluded fields, rollback flag).
 *
 * @mixin Model
 */
trait HasMoonTrailVersioning
{
    /**
     * @return MorphMany<ModelVersion, $this>
     */
    public function versions(): MorphMany
    {
        return new VerifiedVersionMany(ModelVersion::query(), $this, 'model_versions.versionable_type', 'model_versions.versionable_id', $this->getKeyName());
    }

    /** @return MorphOne<ModelVersion, $this> */
    public function latestVersion(): MorphOne
    {
        return new VerifiedLatestVersion(ModelVersion::query(), $this, 'model_versions.versionable_type', 'model_versions.versionable_id', $this->getKeyName());
    }

    public function currentVersionNumber(): int
    {
        return (int) ($this->versions()->max('version') ?? 0);
    }

    /**
     * @return array<int, string>
     */
    public function getVersionExcludedFields(): array
    {
        return $this->versionExcludedFields();
    }

    public function isRollbackAllowed(): bool
    {
        return false;
    }

    protected static function bootHasMoonTrailVersioning(): void
    {
        ObserverRegistrar::registerCurrent();
    }

    protected function initializeHasMoonTrailVersioning(): void
    {
        ObserverRegistrar::registerCurrent();
    }

    /**
     * @return array<int, string>
     */
    protected function versionExcludedFields(): array
    {
        return [
            'password',
            'remember_token',
        ];
    }
}
