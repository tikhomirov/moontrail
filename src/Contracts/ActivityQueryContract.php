<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Contracts;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator as PaginationPaginator;
use Illuminate\Database\Eloquent\Model;

/**
 * @template TActivity of Model
 */
interface ActivityQueryContract
{
    /**
     * @param array<string, mixed> $filters
     * @return LengthAwarePaginator<int, TActivity>|PaginationPaginator<int, TActivity>
     *                                                                                  LengthAwarePaginator — обычный режим; Paginator (simplePaginate) —
     *                                                                                  деградация, когда вычисление счётчика не удалось (timeout/ошибка БД).
     */
    public function paginate(array $filters): LengthAwarePaginator|PaginationPaginator;

    public function find(int|string $id): ?ActivityRecordContract;

    /**
     * @return array{total: int, created: int, updated: int, deleted: int, other: int}|array{}
     *                                                                                         array{} — деградация: вычисление не удалось (timeout/ошибка БД),
     *                                                                                         UI скрывает KPI-карточки.
     */
    public function stats(): array;

    /**
     * @return class-string<TActivity>
     */
    public function modelClass(): string;

    /**
     * @param non-empty-string $column
     * @return list<string>
     */
    public function distinctValues(string $column, ?string $logName = null): array;
}
