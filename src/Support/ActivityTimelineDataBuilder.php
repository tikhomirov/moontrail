<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Auth\Access\AuthorizationException;
use MoonShine\MoonTrail\Contracts\ActivityRecordContract;
use MoonShine\MoonTrail\Diff\DiffComputer;
use MoonShine\MoonTrail\Diff\FieldChange;
use MoonShine\MoonTrail\Models\ModelVersion;
use MoonShine\MoonTrail\Provenance\ActivityProvenance;
use MoonShine\MoonTrail\Provenance\ActivityWriteStatus;

/**
 * Builds computed display data for the ActivityTimeline component.
 */
final readonly class ActivityTimelineDataBuilder
{
    /**
     * Returns a map of version.id → number of changed fields (non-unchanged).
     * Re-resolves links against the authorized canonical subject; never trusts an eager-loaded activity.
     *
     * @param list<ModelVersion> $versions
     * @return array<int, int>
     */
    public function computeChangesCount(array $versions): array
    {
        if (! app(RecordAuthorizationResolver::class)->versionHistoryAvailable()) {
            return [];
        }

        $result = [];

        foreach ($versions as $version) {
            $activity = null;
            $version->activity_id = null;
            $version->setAttribute('rollback_available', false);

            try {
                $authorization = app(RecordAuthorizationResolver::class);
                $subject = $authorization->subject($version->versionable_type, $version->versionable_id);
                $current = $authorization->versionMetadata($version, $subject);
                $provenance = new ActivityProvenance;
                $activity = $provenance->authorizedActivity($current, $subject);
                $version->setAttribute('rollback_available', $provenance->status($current) === ActivityWriteStatus::Recorded ? $activity instanceof ActivityRecordContract : $provenance->canRollback($current, $subject));

                if ($activity instanceof ActivityRecordContract) {
                    $version->activity_id = $current->activity_id;
                }
            } catch (AuthorizationException) {
                // Unknown/unverified/foreign links never become display metadata.
            }

            if (! $activity instanceof ActivityRecordContract) {
                $result[$version->id] = 0;
                continue;
            }

            $changes = DiffComputer::fromAuthorizedActivity($activity);
            $result[$version->id] = count(array_filter(
                $changes,
                static fn (FieldChange $c): bool => $c->type->value !== 'unchanged',
            ));
        }

        return $result;
    }
}
