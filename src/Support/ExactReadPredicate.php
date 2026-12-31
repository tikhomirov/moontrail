<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Exact stored identity, independent of case/accent/padding-insensitive SQL collations. */
final class ExactReadPredicate
{
    /** @return literal-string */
    public static function expression(string $driver, string $column): string
    {
        if (! in_array($column, ['subject_type', 'subject_id', 'model_id', 'causer_id', 'versionable_type', 'versionable_id', 'log_name', 'event', 'identity_digest', 'identity_generation', 'moontrail_correlation'], true)) {
            throw new AuthorizationException('Viewing this record is denied.');
        }

        /** @var literal-string $column Fixed allowlist above. */
        return match ($driver) {
            'sqlite'           => "CAST({$column} AS TEXT) COLLATE BINARY",
            'mysql', 'mariadb' => "CAST({$column} AS BINARY)",
            'pgsql'            => "CAST({$column} AS text) COLLATE \"C\"",
            default            => throw new AuthorizationException('Viewing this record is denied.'),
        };
    }

    /**
     * @template TModel of Model
     *
     * @param Builder<TModel> $query
     * @return Builder<TModel>
     */
    public static function where(Builder $query, string $column, int|string $value, bool $negated = false): Builder
    {
        $driver = $query->getModel()->getConnection()->getDriverName();
        $expression = self::expression($driver, $column);
        $parameter = in_array($driver, ['mysql', 'mariadb'], true) ? 'CAST(? AS BINARY)' : '?';

        if (! $negated && ! in_array($column, ['subject_id', 'model_id', 'causer_id', 'versionable_id'], true)) {
            // Label equality can use the existing index. Polymorphic IDs may be
            // bigint, UUID or text on external stores; an implicit SQL comparison
            // can reject an otherwise valid mixed-key query or coerce a text key.
            $query->where($column, (string) $value);
        }

        return $query->whereRaw($expression . ($negated ? ' != ' : ' = ') . $parameter, [(string) $value]);
    }
}
