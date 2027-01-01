<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use MoonShine\MoonTrail\Models\ModelVersion;

/** Version timelines expose only canonical display metadata; snapshots stay in authorized diff/restore. */
final class VersionViewMetadata
{
    public const COLUMNS = ['id', 'versionable_type', 'versionable_id', 'version', 'event', 'activity_id', 'is_rollback', 'rollback_to_version', 'created_at'];

    public static function from(ModelVersion $version): ModelVersion
    {
        $metadata = $version->newInstance([], true);
        $attributes = array_intersect_key($version->getAttributes(), array_flip(self::COLUMNS));
        $attributes['activity_id'] = null; // Only the verified timeline resolver may attach an activity link.
        $attributes['event'] = SafeAuditLabels::event($attributes['event'] ?? null) ?? 'other';
        $metadata->setRawAttributes($attributes, true);

        return $metadata;
    }
}
