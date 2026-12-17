<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

/**
 * Собирает сводку KPI из агрегата «событие → количество».
 *
 * Общая логика для SpatieActivityQuery и DatabaseActivityQuery,
 * чтобы формат сводки не расходился между драйверами.
 */
final class ActivityStatsSummary
{
    /**
     * @param array<string, mixed> $eventCounts результат pluck('cnt', 'event')
     * @return array{total: int, created: int, updated: int, deleted: int, other: int}
     */
    public static function fromEventCounts(array $eventCounts): array
    {
        $counts = array_map(
            static fn (mixed $value): int => is_numeric($value) ? (int) $value : 0,
            $eventCounts,
        );

        $created = (int) ($counts['created'] ?? 0);
        $updated = (int) ($counts['updated'] ?? 0);
        $deleted = (int) ($counts['deleted'] ?? 0);
        $total = array_sum($counts);

        return [
            'total'   => $total,
            'created' => $created,
            'updated' => $updated,
            'deleted' => $deleted,
            'other'   => max(0, $total - $created - $updated - $deleted),
        ];
    }
}
