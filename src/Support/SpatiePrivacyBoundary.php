<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use MoonShine\MoonTrail\Exceptions\PrivacyPolicyException;
use MoonShine\MoonTrail\Traits\HasMoonTrailActivity;
use MoonShine\MoonTrail\Versioning\VersionIdentity;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;
use WeakMap;

/** Final stock-Spatie creating boundary, after model options and tapActivity overrides. */
final class SpatiePrivacyBoundary
{
    /** @var WeakMap<Activity,array{subject:Model,event:string,log:?string,correlation:?string,trait:bool}>|null */
    private static ?WeakMap $owned = null;

    public static function mark(mixed $activity, Model $subject, string $event, ?string $log, ?string $correlation = null, bool $trait = false): void
    {
        if (! $activity instanceof Activity || $activity::class !== Activity::class) {
            throw new PrivacyPolicyException;
        }

        self::$owned ??= new WeakMap;
        self::$owned[$activity] = ['subject' => $subject, 'event' => $event, 'log' => $log, 'correlation' => $correlation, 'trait' => $trait];
    }

    public static function markTrait(mixed $activity, Model $subject): void
    {
        if (! $activity instanceof Activity || $activity::class !== Activity::class) {
            throw new PrivacyPolicyException;
        }

        $event = is_string($activity->event) ? $activity->event : '';
        $log = app(AuditPayloadSanitizer::class)->logName(['log_name' => $activity->log_name]);
        self::mark($activity, $subject, $event, $log, trait: true);
    }

    public static function sanitize(Activity $activity): void
    {
        $owned = self::$owned[$activity] ?? null;
        $subject = $owned['subject'] ?? ($activity->relationLoaded('subject') ? $activity->getRelation('subject') : null);

        if (! $subject instanceof Model) {
            return;
        }

        $traits = class_uses_recursive($subject);

        if ($owned === null && (! in_array(HasMoonTrailActivity::class, $traits, true) || ! in_array(LogsActivity::class, $traits, true))) {
            return;
        }

        $policy = app(AuditPayloadSanitizer::class);
        $properties = $activity->properties;
        $values = $properties instanceof Collection ? $properties->all() : $properties;
        $event = $owned['event'] ?? (is_string($activity->event) ? $activity->event : '');
        $log = $owned !== null ? $owned['log'] : $policy->logName(['log_name' => $activity->log_name]);

        if ($owned !== null) {
            $activity->subject()->associate($subject);
        }

        $subjectKey = VersionIdentity::modelKey($subject);
        $causer = $activity->relationLoaded('causer') ? $activity->getRelation('causer') : null;

        if ($causer instanceof Model) {
            $activity->causer()->associate($causer);
            $causerKey = VersionIdentity::modelKey($causer);
        } else {
            if (($activity->getAttributes()['causer_id'] ?? null) !== null || ($activity->getAttributes()['causer_type'] ?? null) !== null) {
                throw new PrivacyPolicyException;
            }
            $causerKey = null;
        }
        IdentityStorage::assertCompatible($activity, ['subject_id' => $subjectKey, 'causer_id' => $causerKey]);
        OwnedActivitySchema::assertReady($activity);
        $activity->setAttribute('subject_id', $subjectKey);
        $activity->setAttribute('causer_id', $causerKey);

        $activity->properties = collect($policy->properties(is_array($values) ? $values : [], $subject));
        $activity->description = $policy->description($event);
        $activity->event = $event;
        $activity->log_name = $log;
        // Only the package-owned direct writer may establish correlation; tapActivity/client data cannot manufacture it.
        $correlation = $owned['correlation'] ?? null;

        if ($correlation !== null || array_key_exists('moontrail_correlation', $activity->getAttributes())) {
            $activity->setAttribute('moontrail_correlation', $correlation);
        }

        if (array_key_exists('moontrail_version_binding', $activity->getAttributes())) {
            $activity->setAttribute('moontrail_version_binding', null);
        }

    }

    public static function markedSubject(Activity $activity): ?Model
    {
        return self::$owned[$activity]['subject'] ?? null;
    }

    public static function isTrait(Activity $activity): bool
    {
        return self::$owned[$activity]['trait'] ?? false;
    }

    public static function forget(Activity $activity): void
    {
        if (self::$owned instanceof WeakMap) {
            unset(self::$owned[$activity]);
        }
    }
}
