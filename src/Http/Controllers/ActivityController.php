<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use MoonShine\MoonTrail\Contracts\ActivityQueryContract;
use MoonShine\MoonTrail\Contracts\ActivityRecordContract;
use MoonShine\MoonTrail\Contracts\DiffRendererContract;
use MoonShine\MoonTrail\Diff\DiffComputer;
use MoonShine\MoonTrail\Provenance\ActivityProvenance;
use MoonShine\MoonTrail\Support\ActivityAuthorizationResolver;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;
use MoonShine\MoonTrail\Support\SafeAuditLabels;

final readonly class ActivityController
{
    /**
     * @param ActivityQueryContract<Model> $activityQuery
     */
    public function __construct(
        private ActivityQueryContract $activityQuery,
        private DiffRendererContract $diffRenderer,
        private ActivityAuthorizationResolver $authorization,
    ) {}

    public function diff(int|string $activity): JsonResponse
    {
        $activityModel = $this->authorization->find($this->activityQuery, $activity);

        if (! $activityModel instanceof ActivityRecordContract) {
            throw (new ModelNotFoundException)->setModel(Model::class, [$activity]);
        }

        return $this->render($activityModel);
    }

    public function versionDiff(int|string $version): JsonResponse
    {
        try {
            $records = app(RecordAuthorizationResolver::class);
            $reference = $records->version($version, metadataOnly: true);
            $subject = $records->subject($reference->versionable_type, $reference->versionable_id, current: true);
            $activity = (new ActivityProvenance)->authorizedActivity($reference, $subject);

            if (! $activity instanceof ActivityRecordContract) {
                abort(404);
            }

            return $this->render($activity);
        } catch (AuthorizationException) {
            abort(404);
        }
    }

    private function render(ActivityRecordContract $activityModel): JsonResponse
    {
        try {
            $changes = DiffComputer::fromAuthorizedActivity($activityModel);
        } catch (AuthorizationException) {
            abort(404);
        }

        return response()->json([
            'html'  => $this->diffRenderer->render($changes),
            'event' => SafeAuditLabels::event($activityModel->getEvent()),
        ]);
    }
}
