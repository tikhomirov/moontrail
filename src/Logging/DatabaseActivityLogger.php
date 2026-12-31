<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Logging;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Contracts\ProvenanceActivityLoggerContract;
use MoonShine\MoonTrail\Events\ActivityLogged;
use MoonShine\MoonTrail\Models\MoonTrailActivity;
use MoonShine\MoonTrail\Provenance\ActivityProvenance;
use MoonShine\MoonTrail\Provenance\ActivityWriteResult;
use MoonShine\MoonTrail\Provenance\ActivityWriteStatus;
use MoonShine\MoonTrail\Support\AuditPayloadSanitizer;
use MoonShine\MoonTrail\Support\CommittedEvent;
use MoonShine\MoonTrail\Support\IdentityStorage;
use MoonShine\MoonTrail\Support\OwnedActivitySchema;
use MoonShine\MoonTrail\Versioning\VersionIdentity;

final class DatabaseActivityLogger implements ProvenanceActivityLoggerContract
{
    public function log(Model $model, string $event, array $data = []): ?int
    {
        return $this->write($model, $event, $data)->activityId;
    }

    public function connection(): Connection
    {
        return (new MoonTrailActivity)->getConnection();
    }

    public function write(Model $model, string $event, array $data = []): ActivityWriteResult
    {
        $causer = $data['causer'] ?? null;
        $sanitizer = app(AuditPayloadSanitizer::class);
        $logName = $sanitizer->logName($data);
        $properties = $sanitizer->properties($data, $model);

        $activity = new MoonTrailActivity;
        $subjectKey = VersionIdentity::modelKey($model);
        $causerKey = $causer instanceof Model ? VersionIdentity::modelKey($causer) : null;
        IdentityStorage::assertCompatible($activity, ['subject_id' => $subjectKey, 'model_id' => $subjectKey, 'causer_id' => $causerKey]);
        OwnedActivitySchema::assertReady($activity);
        $provenance = new ActivityProvenance;
        $correlation = $provenance->newCorrelation($model, $activity);
        $activity->fill([
            'log_name'     => $logName,
            'subject_type' => $model->getMorphClass(),
            'subject_id'   => $subjectKey,
            'model_type'   => $model->getMorphClass(),
            'model_id'     => $subjectKey,
            'event'        => $event,
            'properties'   => $properties,
            'causer_type'  => $causer instanceof Model ? $causer->getMorphClass() : null,
            'causer_id'    => $causerKey,
            'description'  => $sanitizer->description($event),
        ]);

        if ($correlation !== null) {
            $activity->forceFill(['moontrail_correlation' => $correlation]);
        }

        if (! $activity->save() || ! $activity->exists) {
            return ActivityWriteResult::unverified(ActivityWriteStatus::Failed);
        }
        $result = $provenance->result($model, $event, $logName, $activity, $correlation);

        if ($result->activityId !== null) {
            CommittedEvent::dispatch($activity->getConnection(), new ActivityLogged($model, $event, $sanitizer->eventEnvelope($properties, $event, $logName), $result->activityId));
        }

        return $result;
    }
}
