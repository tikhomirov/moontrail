<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Eloquent\Model;

final readonly class ActivityRuntime
{
    /**
     * @param class-string<Model> $activityModel
     */
    public function __construct(
        public string $configuredDriver,
        public string $resolvedDriver,
        public string $activityModel,
        public bool $supportsModelDetail,
        public bool $supportsDynamicFilterOptions,
        public ?string $configuredActivityModel = null,
    ) {}

    /** The package-managed application snapshot; standalone trusted probes may resolve their own runtime. */
    public static function current(): self
    {
        return app()->bound(self::class) ? app(self::class) : (new ActivityRuntimeResolver)->resolve();
    }
}
