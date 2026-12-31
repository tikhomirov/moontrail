<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Logging;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Contracts\ProvenanceActivityLoggerContract;
use MoonShine\MoonTrail\Events\ActivityLogged;
use MoonShine\MoonTrail\Exceptions\PrivacyPolicyException;
use MoonShine\MoonTrail\Provenance\ActivityProvenance;
use MoonShine\MoonTrail\Provenance\ActivityWriteResult;
use MoonShine\MoonTrail\Provenance\ActivityWriteStatus;
use MoonShine\MoonTrail\Support\AuditPayloadSanitizer;
use MoonShine\MoonTrail\Support\CommittedEvent;
use MoonShine\MoonTrail\Support\IdentityStorage;
use MoonShine\MoonTrail\Support\OwnedActivitySchema;
use MoonShine\MoonTrail\Support\SpatiePrivacyBoundary;
use MoonShine\MoonTrail\Versioning\VersionIdentity;
use Spatie\Activitylog\ActivityLogStatus;
use Spatie\Activitylog\Models\Activity;

final class SpatieActivityLogger implements ProvenanceActivityLoggerContract
{
    public function log(Model $model, string $event, array $data = []): ?int
    {
        return $this->write($model, $event, $data)->activityId;
    }

    public function connection(): Connection
    {
        return (new Activity)->getConnection();
    }

    public function write(Model $model, string $event, array $data = []): ActivityWriteResult
    {
        if (! function_exists('activity') || (app()->bound(ActivityLogStatus::class) && app(ActivityLogStatus::class)->disabled())) {
            return ActivityWriteResult::unverified(ActivityWriteStatus::Disabled);
        }

        $sanitizer = app(AuditPayloadSanitizer::class);
        $logName = $sanitizer->logName($data);
        $properties = $sanitizer->properties($data, $model);
        $builder = activity();

        if (! $builder instanceof ProtectedSpatieLogger) {
            throw new PrivacyPolicyException;
        }

        if ($builder->loggingDisabled()) {
            return ActivityWriteResult::unverified(ActivityWriteStatus::Disabled);
        }
        $causer = $data['causer'] ?? null;
        $prototype = new Activity;
        $subjectKey = VersionIdentity::modelKey($model);
        $causerKey = $causer instanceof Model ? VersionIdentity::modelKey($causer) : null;
        IdentityStorage::assertCompatible($prototype, ['subject_id' => $subjectKey, 'causer_id' => $causerKey]);
        OwnedActivitySchema::assertReady($prototype);
        $provenance = new ActivityProvenance;
        $correlation = $provenance->newCorrelation($model, $prototype);
        $builder
            ->useLog($logName)
            ->performedOn($model)
            ->event($event)
            ->withProperties($properties)
            ->tap(static function (mixed $activity) use ($model, $event, $logName, $correlation): void {
                SpatiePrivacyBoundary::mark($activity, $model, $event, $logName, $correlation);
            });

        if ($causer instanceof Model) {
            $builder->causedBy($causer);
        }

        $activity = $builder->log($sanitizer->description($event));

        if (! $activity instanceof Activity || ! $activity->exists) {
            return ActivityWriteResult::unverified(ActivityWriteStatus::Failed);
        }
        $result = $provenance->result($model, $event, $logName, $activity, $correlation);

        if ($result->activityId !== null) {
            CommittedEvent::dispatch($activity->getConnection(), new ActivityLogged($model, $event, $sanitizer->eventEnvelope($properties, $event, $logName), $result->activityId));
        }

        return $result;
    }
}
