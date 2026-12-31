<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Diff;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use MoonShine\MoonTrail\Contracts\ActivityRecordContract;
use MoonShine\MoonTrail\Enums\ChangeType;
use MoonShine\MoonTrail\Exceptions\PrivacyPolicyException;
use MoonShine\MoonTrail\Support\ActivityAuthorizationResolver;
use MoonShine\MoonTrail\Support\AuditPayloadSanitizer;
use MoonShine\MoonTrail\Support\RecordAuthorizationResolver;
use MoonShine\MoonTrail\Support\SensitiveDataPolicy;

final class DiffComputer
{
    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param array<int, string> $hiddenFields
     * @param array<int, string> $maskedFields
     * @return array<string, FieldChange>
     */
    public static function compute(array $before, array $after, array $hiddenFields = [], array $maskedFields = [], ?Model $subject = null, bool $version = false): array
    {
        $policy = SensitiveDataPolicy::for($subject, $version, $hiddenFields, $maskedFields);
        $before = $policy->sanitize($before);
        $after = $policy->sanitize($after);
        $keys = array_values(array_unique(array_merge(array_keys($before), array_keys($after))));

        $changes = collect($keys)
            ->mapWithKeys(static function (string $key) use ($before, $after): array {
                $oldExists = array_key_exists($key, $before);
                $newExists = array_key_exists($key, $after);
                $oldValue = $before[$key] ?? null;
                $newValue = $after[$key] ?? null;

                if (! $oldExists && $newExists) {
                    $type = ChangeType::Added;
                } elseif ($oldExists && ! $newExists) {
                    $type = ChangeType::Removed;
                } elseif ($oldValue !== $newValue) {
                    $type = ChangeType::Modified;
                } else {
                    $type = ChangeType::Unchanged;
                }

                return [
                    $key => new FieldChange(
                        field: $key,
                        oldValue: $oldValue,
                        newValue: $newValue,
                        type: $type,
                        masked: false,
                    ),
                ];
            })
            ->sortBy(static fn (FieldChange $change): int => $change->type === ChangeType::Unchanged ? 1 : 0);

        /** @var array<string, FieldChange> $result */
        $result = $changes->all();

        return $result;
    }

    /**
     * @param Collection<string, mixed>|array<string, mixed>|null $properties
     * @return array<string, FieldChange>
     */
    public static function fromActivityProperties(Collection|array|null $properties, ?string $event = null, ?Model $subject = null): array
    {
        $properties = (new AuditPayloadSanitizer)->properties($properties instanceof Collection ? $properties->all() : ($properties ?? []), $subject);
        $attributes = $properties['attributes'];
        $old = $properties['old'];
        $changed = $properties['changed'];

        if ($attributes === [] && $changed !== []) {
            $attributes = $changed;
        }

        $isUpdateEvent = $event === 'updated' || $event === 'reverted' || ($old !== [] && $attributes !== []);

        if ($isUpdateEvent && $old !== []) {
            foreach ($attributes as $key => $value) {
                if (! array_key_exists($key, $old) && ! array_key_exists($key, $changed)) {
                    $old[$key] = $value;
                }
            }
        }

        return self::compute(before: $old, after: $attributes, subject: $subject);
    }

    /**
     * @return array<string, FieldChange>
     */
    public static function fromActivity(ActivityRecordContract $activity, ?Model $subject = null): array
    {
        return self::fromActivityProperties($activity->getProperties(), $activity->getEvent(), $subject);
    }

    /** @return array<string, FieldChange> */
    public static function fromAuthorizedActivity(ActivityRecordContract $activity): array
    {
        app(ActivityAuthorizationResolver::class)->authorize($activity);
        $subject = app(RecordAuthorizationResolver::class)->subject($activity->getSubjectType(), $activity->getSubjectId());

        try {
            return self::fromActivity($activity, $subject);
        } catch (PrivacyPolicyException) {
            self::denyPrivacy();
        }
    }

    private static function denyPrivacy(): never
    {
        throw new AuthorizationException('Viewing this record is denied.');
    }
}
