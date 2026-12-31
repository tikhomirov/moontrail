<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use MoonShine\MoonTrail\Enums\ActivityEvent;

/** Only package-owned and explicitly host-approved identifiers may be displayed. */
final class SafeAuditLabels
{
    /** @return list<string> */
    public static function events(): array
    {
        return self::approved(array_merge(array_column(ActivityEvent::cases(), 'value'), MoonTrailConfig::filterStaticValues('events')), 20);
    }

    /** @return list<string> */
    public static function logs(): array
    {
        return self::approved(array_merge(['default'], MoonTrailConfig::isolatedLogNames(), MoonTrailConfig::filterStaticValues('log_names')), 60);
    }

    public static function event(mixed $value): ?string
    {
        return is_string($value) && in_array($value, self::events(), true) ? $value : null;
    }

    public static function log(mixed $value): ?string
    {
        return is_string($value) && in_array($value, self::logs(), true) ? $value : null;
    }

    public static function eventLabel(mixed $value): string
    {
        $event = self::event($value);

        return $event === null ? (string) __('moontrail::ui.event_other') : (ActivityEvent::tryFrom($event)?->label() ?? $event);
    }

    /**
     * @param array<array-key,mixed> $values
     * @return list<string>
     */
    private static function approved(array $values, int $limit): array
    {
        return array_slice(array_values(array_unique(array_filter($values, static fn (mixed $value): bool => is_string($value) && $value !== '' && mb_strlen($value) <= 255))), 0, $limit);
    }
}
