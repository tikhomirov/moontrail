<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Components\ActivityTimeline;
use MoonShine\MoonTrail\Contracts\ActivityFormatterContract;
use MoonShine\MoonTrail\Contracts\ActivityRecordContract;
use MoonShine\MoonTrail\Diff\DiffComputer;

/**
 * Prepares display data for Activity detail sections and provides
 * reusable HTML rendering helpers for index/detail fields.
 */
final readonly class ActivityDetailPresenter
{
    public function __construct(
        private ActivityFormatterContract $formatter,
        private ActivityRecordFactory $recordFactory,
    ) {}

    // -------------------------------------------------------------------------
    // Data builders for detail section Blade partials
    // -------------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function generalData(Model $activity): array
    {
        $dateFormat = MoonTrailConfig::uiDateFormat();

        $record = $this->recordFactory->fromModel($activity);
        app(ActivityAuthorizationResolver::class)->authorize($record);
        $rawKey = $record->getId();

        return [
            'id'          => (string) $rawKey,
            'logName'     => SafeAuditLabels::log($activity->getAttribute('log_name')),
            'event'       => SafeAuditLabels::event($record->getEvent()),
            'description' => SafeAuditLabels::eventLabel($record->getEvent()),
            'date'        => $record->getCreatedAt()->format($dateFormat),
        ];
    }

    /** @return array<string, mixed> */
    public function relationsData(Model $activity): array
    {
        $record = $this->recordFactory->fromModel($activity);

        app(ActivityAuthorizationResolver::class)->authorize($record);

        return [
            'causer' => [
                'morphType' => null,
                'morphId'   => null,
                'model'     => null,
            ],
            'subject' => [
                'morphType' => $record->getSubjectType(),
                'morphId'   => $record->getSubjectId(),
                'model'     => null,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function changesData(Model $activity): array
    {
        $record = $this->recordFactory->fromModel($activity);

        return [
            'changes' => DiffComputer::fromAuthorizedActivity($record),
        ];
    }

    /**
     * Returns an empty array when there is nothing to render (no subject or no versions).
     *
     * @return array<string, mixed>
     */
    public function historyData(Model $activity): array
    {
        $record = $this->recordFactory->fromModel($activity);

        if ($record->getSubjectType() === null || $record->getSubjectId() === null) {
            return [];
        }

        app(ActivityAuthorizationResolver::class)->authorize($record);
        $authorization = app(RecordAuthorizationResolver::class);

        if (! $authorization->versionHistoryAvailable()) {
            return ['timeline' => ActivityTimeline::make(label: (string) __('moontrail::ui.history'))];
        }

        $subject = $authorization->subject($record->getSubjectType(), $record->getSubjectId());
        $perPage = MoonTrailConfig::uiPerPage();

        $versions = $authorization->versions($subject)
            ->latest('version')
            ->limit($perPage)
            ->get(VersionViewMetadata::COLUMNS)
            ->all();

        if ($versions === []) {
            return [];
        }

        return [
            'timeline' => ActivityTimeline::make(
                label: (string) __('moontrail::ui.history'),
            )->setVersions(array_values($versions), $subject),
        ];
    }

    public function formatDescription(ActivityRecordContract $activity): string
    {
        $formatted = $this->formatter->format($activity);
        $description = $formatted['description'];

        if ($description !== '') {
            return $description;
        }

        return $activity->getDescription() ?: '—';
    }
}
