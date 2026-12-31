<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Versioning;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use RuntimeException;

final readonly class VersionIdentity
{
    public function __construct(public string $type, public string $key, public string $class, public string $table, public ?string $anchor) {}

    public static function for(Model $model, bool $includeAnchor = true, bool $createdCapture = false): self
    {
        $key = self::modelKey($model);
        $type = $model->getMorphClass();
        $mapped = Relation::getMorphedModel($type);

        if (($mapped !== null && $mapped !== $model::class) || ($mapped === null && $type !== $model::class)) {
            throw new RuntimeException('Version identity is unavailable.');
        }

        if (! $includeAnchor) {
            return new self($type, $key, $model::class, $model->getTable(), null);
        }
        $configured = config('moontrail.versioning.generation_attributes', []);

        if (! is_array($configured)) {
            throw new RuntimeException('Invalid version generation configuration.');
        }
        $attribute = $configured[$model::class] ?? null;

        if ($attribute !== null && (! is_string($attribute) || $attribute === '')) {
            throw new RuntimeException('Invalid version generation configuration.');
        }
        $column = $attribute ?? $model->getCreatedAtColumn();
        $value = $column === null ? null : $model->getRawOriginal($column);

        // Eloquent's created event precedes syncOriginal; only that synchronous
        // new-model capture may use the just-inserted current attributes.
        if ($column !== null && $createdCapture && $model->wasRecentlyCreated && $model->exists
            && ! array_key_exists($column, $model->getRawOriginal())) {
            $value = $model->getAttributes()[$column] ?? null;
        }

        if ($attribute !== null && ((! is_string($value) && ! is_int($value)) || (string) $value === '')) {
            throw new RuntimeException('Version generation is unavailable.');
        }
        $anchor = is_string($value) || is_int($value)
            ? hash('sha256', serialize([$attribute ?? $model->getCreatedAtColumn(), $value]))
            : null;

        return new self($type, $key, $model::class, $model->getTable(), $anchor);
    }

    public static function canonicalKey(mixed $key): string
    {
        if (! is_int($key) && ! is_string($key)) {
            throw new RuntimeException('Version identity is unavailable.');
        }
        $key = (string) $key;

        if (self::decimal($key)
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $key) === 1
            || preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $key) === 1) {
            return $key;
        }

        throw new RuntimeException('Version identity is unavailable.');
    }

    /** Validate the raw stored key before an Eloquent integer cast can silently coerce it. */
    public static function modelKey(Model $model): string
    {
        $raw = self::canonicalKey($model->getAttributes()[$model->getKeyName()] ?? null);
        $key = self::canonicalKey($model->getKey());

        if ($raw !== $key || (! in_array($model->getKeyType(), ['int', 'integer'], true) && $model->getKeyType() !== 'string')
            || ($model->getKeyType() !== 'string' && ! self::decimal($key))) {
            throw new RuntimeException('Version identity is unavailable.');
        }

        return $key;
    }

    public static function decimal(string $key): bool
    {
        return preg_match('/^(0|[1-9][0-9]*)$/D', $key) === 1
            && (mb_strlen($key) < 19 || (mb_strlen($key) === 19 && strcmp($key, (string) PHP_INT_MAX) <= 0));
    }

    /** @return list<string> Exact mixed keys in free text, without treating UUID/ULID digits as separate IDs. */
    public static function searchKeys(string $search): array
    {
        $keys = [];
        $rest = preg_replace_callback('/(?<![A-Za-z0-9-])(?:[A-Za-z0-9]{8}-[A-Za-z0-9]{4}-[A-Za-z0-9]{4}-[A-Za-z0-9]{4}-[A-Za-z0-9]{12}|[A-Za-z0-9]{26})(?![A-Za-z0-9-])/', static function (array $match) use (&$keys): string {
            try {
                $keys[] = self::canonicalKey($match[0]);
            } catch (RuntimeException) {
                // Invalid/case-variant identifier must not be reinterpreted as numeric fragments.
            }

            return ' ';
        }, $search) ?? '';
        preg_match_all('/[0-9]+/', $rest, $numeric);

        foreach ($numeric[0] as $key) {
            if (self::decimal($key)) {
                $keys[] = $key;
            }
        }

        return array_slice(array_values(array_unique($keys)), 0, 10);
    }

    public static function digest(string $store, string $type, string $key): string
    {
        return hash('sha256', mb_strlen($store, '8bit') . ':' . $store . mb_strlen($type, '8bit') . ':' . $type . mb_strlen($key, '8bit') . ':' . $key);
    }
}
