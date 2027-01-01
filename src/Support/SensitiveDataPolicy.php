<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use MoonShine\MoonTrail\Exceptions\PrivacyPolicyException;
use stdClass;
use Throwable;

/**
 * Named field policy. Hidden and masked are both omitted: no value/presence/equality
 * inference, and no placeholder can reach a new snapshot. Only proven cast
 * containers are normalized; no accessors or arbitrary object serialization.
 */
final readonly class SensitiveDataPolicy
{
    private const MAX_DEPTH = 16;

    private const MAX_NODES = 10000;

    private const MAX_BYTES = 1048576;

    /**
     * @param list<string> $rules
     * @param array<string,string> $casts
     */
    private function __construct(private array $rules, private array $casts) {}

    /**
     * @param array<int,string> $additionalHidden
     * @param array<int,string> $additionalMasked
     */
    public static function for(?Model $model = null, bool $version = false, array $additionalHidden = [], array $additionalMasked = []): self
    {
        try {
            $sources = [
                config('moontrail.ui.hidden_fields', []),
                config('moontrail.sensitive_hide', []),
                config('moontrail.ui.masked_fields', []),
                $additionalHidden,
                $additionalMasked,
                $model?->getHidden() ?? [],
            ];

            if ($version && $model instanceof Model && method_exists($model, 'getVersionExcludedFields')) {
                $sources[] = $model->getVersionExcludedFields();
            }
            $rules = [];

            foreach ($sources as $source) {
                if (! is_array($source) || ! array_is_list($source)) {
                    throw new PrivacyPolicyException;
                }

                foreach ($source as $rule) {
                    if (! is_string($rule) || preg_match('/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*$/D', $rule) !== 1 || mb_strlen($rule) > 256) {
                        throw new PrivacyPolicyException;
                    }

                    $rules[] = self::fold($rule);

                    if (count($rules) > 1000) {
                        throw new PrivacyPolicyException;
                    }
                }
            }

            return new self(array_values(array_unique($rules)), $model?->getCasts() ?? []);
        } catch (Throwable) {
            throw new PrivacyPolicyException;
        }
    }

    /**
     * @param array<array-key,mixed> $values
     * @return array<string,mixed>
     */
    public function sanitize(array $values): array
    {
        if (count($values) > self::MAX_NODES) {
            throw new PrivacyPolicyException;
        }

        $nodes = 0;
        $bytes = 0;
        $result = [];

        foreach ($values as $key => $value) {
            $bytes += mb_strlen((string) $key, '8bit');

            if ($bytes > self::MAX_BYTES) {
                throw new PrivacyPolicyException;
            }

            if (! is_string($key) || $this->protected([$key])) {
                continue;
            }

            $normalized = $this->normalize($key, $value);

            if (! $normalized['ok']) {
                continue;
            }

            $clean = $this->clean($normalized['value'], [$key], 1, $nodes, $bytes, $this->jsonCast($key));

            if ($clean['ok']) {
                $result[$key] = $clean['value'];
            }
        }

        return $result;
    }

    /**
     * @param list<string> $path
     */
    public function protected(array $path): bool
    {
        foreach ($this->pathVariants($path) as $variant) {
            // A protected ancestor protects every descendant, including flattened
            // literal keys and matching segments in the middle of a path.
            $delimited = '.' . implode('.', $variant) . '.';

            foreach ($this->rules as $rule) {
                if (str_contains($delimited, '.' . $rule . '.')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Is this path an ancestor of an explicit protected dotted path?
     *
     * @param list<string> $path
     */
    public function nestedProtection(array $path): bool
    {
        foreach ($this->pathVariants($path) as $variant) {
            foreach ($this->rules as $rule) {
                $parts = explode('.', $rule);
                for ($n = 1; $n < count($parts) && $n <= count($variant); $n++) {
                    if (array_slice($variant, -$n) === array_slice($parts, 0, $n)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    public function jsonCast(string $key): bool
    {
        return in_array($this->cast($key), ['array', 'json', 'object', 'collection'], true);
    }

    public function supportedScalarCast(string $key): bool
    {
        return in_array($this->cast($key), [null, 'int', 'integer', 'real', 'float', 'double', 'decimal', 'string', 'bool', 'boolean', 'date', 'datetime', 'immutable_date', 'immutable_datetime', 'timestamp'], true);
    }

    /**
     * @return array{ok:bool,value:mixed}
     */
    public function normalize(string $key, mixed $value): array
    {
        if ($this->jsonCast($key)) {
            if (is_string($value)) {
                if (mb_strlen($value, '8bit') > self::MAX_BYTES) {
                    throw new PrivacyPolicyException;
                }

                try {
                    $value = json_decode($value, false, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
                } catch (Throwable) {
                    return self::omit();
                }
            } elseif ($value instanceof Collection && $this->cast($key) === 'collection') {
                $value = $value->all();
            }

            if ($value !== null && ! is_array($value) && ! $value instanceof stdClass) {
                return self::omit();
            }

            return ['ok' => true, 'value' => $value];
        }

        if (! $this->supportedScalarCast($key)) {
            return self::omit();
        }

        // Already structured plain payloads may be inspected; arbitrary raw text is not decoded.
        return ['ok' => true, 'value' => $value];
    }

    private static function fold(string $value): string
    {
        // Explicit ASCII-only case insensitivity, independent of locale.
        return strtr($value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    /**
     * @return array{ok:false,value:null}
     */
    private static function omit(): array
    {
        return ['ok' => false, 'value' => null];
    }

    /**
     * Conservative variants: literal keys, flattened dotted segments, and non-index paths.
     *
     * @param list<string> $path
     * @return list<list<string>>
     */
    private function pathVariants(array $path): array
    {
        $path = array_map(self::fold(...), $path);
        $flat = [];

        foreach ($path as $key) {
            array_push($flat, ...explode('.', $key));
        }

        return [$path, $flat, array_values(array_filter($flat, static fn (string $key): bool => ! ctype_digit($key)))];
    }

    /**
     * @param list<string> $path
     * @return array{ok:bool,value:mixed}
     */
    private function clean(mixed $value, array $path, int $depth, int &$nodes, int &$bytes, bool $jsonObjects): array
    {
        if (++$nodes > self::MAX_NODES || $depth > self::MAX_DEPTH) {
            throw new PrivacyPolicyException;
        }

        if ($value instanceof stdClass) {
            if (! $jsonObjects) {
                return self::omit();
            }

            // JSON objects with numeric-only keys can collapse into a PHP list;
            // deny ambiguous representation rather than change container identity.
            $value = get_object_vars($value);

            if (array_is_list($value)) {
                return self::omit();
            }
        }

        if (is_array($value)) {
            $list = array_is_list($value);
            $result = [];

            foreach ($value as $key => $child) {
                $bytes += mb_strlen((string) $key, '8bit');

                if ($bytes > self::MAX_BYTES) {
                    throw new PrivacyPolicyException;
                }

                $childPath = [...$path, (string) $key];

                if ($this->protected($childPath)) {
                    if ($list) {
                        return self::omit();
                    }
                    continue;
                }

                $clean = $this->clean($child, $childPath, $depth + 1, $nodes, $bytes, $jsonObjects);

                if (! $clean['ok']) {
                    if ($list) {
                        return self::omit();
                    }
                    continue;
                }

                $result[$key] = $clean['value'];
            }

            if (! $list && array_is_list($result)) {
                return self::omit();
            }

            return ['ok' => true, 'value' => $result];
        }

        if ($this->nestedProtection($path)) {
            return self::omit(); // ambiguous protected branch became a scalar
        }

        if ($value === null || is_bool($value) || is_int($value) || (is_float($value) && is_finite($value))) {
            return ['ok' => true, 'value' => $value];
        }

        if (is_string($value)) {
            if (preg_match('//u', $value) !== 1) {
                return self::omit();
            }

            $bytes += mb_strlen($value, '8bit');

            if ($bytes > self::MAX_BYTES) {
                throw new PrivacyPolicyException;
            }

            return ['ok' => true, 'value' => $value];
        }

        return self::omit();
    }

    private function cast(string $key): ?string
    {
        $cast = $this->casts[$key] ?? null;

        return is_string($cast) ? explode(':', $cast, 2)[0] : null;
    }
}
