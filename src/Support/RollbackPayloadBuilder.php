<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Eloquent\Model;
use stdClass;

/** Builds a restore payload from a freshly locked model; never writes historical protected data. */
final class RollbackPayloadBuilder
{
    /**
     * @param array<string,mixed> $snapshot
     * @return array<string,mixed>
     */
    public function build(Model $current, array $snapshot): array
    {
        $policy = SensitiveDataPolicy::for($current, version: true);
        $candidate = array_intersect_key($snapshot, array_flip($current->getFillable()));
        $safe = $policy->sanitize($candidate);
        $attributes = $current->getAttributes();
        $payload = [];
        $changed = false;

        foreach ($safe as $key => $value) {
            if ($current->hasSetMutator($key) || $current->hasAttributeSetMutator($key)
                || (! $policy->jsonCast($key) && ! $policy->supportedScalarCast($key))
                || $this->containsMarker($snapshot[$key])) {
                continue;
            }

            $raw = $policy->normalize($key, $attributes[$key] ?? null);

            if (! $raw['ok']) {
                continue;
            }

            $valid = true;
            $existing = $this->container($raw['value'], $valid);

            if (! $valid || $this->containsMarker($existing)) {
                continue;
            }

            // Existing containers are held intact unless a safe snapshot sibling can be merged.
            $replacement = $this->merge($existing, $value, $policy, [$key], array_key_exists($key, $attributes));

            if (! $replacement['ok']) {
                continue;
            }

            $payload[$key] = $replacement['value'];
            $changed = $changed || $replacement['value'] !== $existing || ! array_key_exists($key, $attributes);
        }

        // Soft-delete restoration is an independent change when at least one valid payload field remains.
        $restoring = method_exists($current, 'trashed') && $current->trashed();

        return $changed || $restoring || $payload === $candidate ? $payload : [];
    }

    private function containsMarker(mixed $value, int $depth = 0): bool
    {
        if ($depth > 16 || $value === '********') {
            return true;
        }

        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->containsMarker($item, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function container(mixed $value, bool &$valid, int $depth = 0): mixed
    {
        if ($depth > 16) {
            $valid = false;

            return null;
        }

        if ($value instanceof stdClass) {
            $value = get_object_vars($value);

            if (array_is_list($value)) {
                $valid = false;

                return null;
            }
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->container($item, $valid, $depth + 1);
            }
        } elseif ($value !== null && ! is_scalar($value)) {
            $valid = false;
        }

        return $value;
    }

    /**
     * @param list<string> $path
     * @return array{ok:bool,value:mixed}
     */
    private function merge(mixed $current, mixed $snapshot, SensitiveDataPolicy $policy, array $path, bool $exists): array
    {
        if ($policy->protected($path) || $this->containsMarker($snapshot)) {
            return ['ok' => false, 'value' => null];
        }

        if (is_array($current) && is_array($snapshot)) {
            if (array_is_list($current) || array_is_list($snapshot)) {
                // Positional scalar lists of equal size are safe; nested or shifted identity is not proven.
                if (! array_is_list($current) || ! array_is_list($snapshot)
                    || count($current) !== count($snapshot) || $policy->nestedProtection($path)) {
                    return ['ok' => false, 'value' => null];
                }

                foreach ($snapshot as $index => $value) {
                    if (is_array($current[$index]) || is_array($value) || $policy->protected([...$path, (string) $index])) {
                        return ['ok' => false, 'value' => null];
                    }
                }

                return ['ok' => true, 'value' => $snapshot];
            }

            $result = $current;

            foreach ($snapshot as $key => $value) {
                $has = array_key_exists($key, $current);
                $part = $this->merge($current[$key] ?? null, $value, $policy, [...$path, (string) $key], $has);

                if ($part['ok']) {
                    $result[$key] = $part['value'];
                }
            }

            return ['ok' => true, 'value' => $result];
        }

        // A missing or differently shaped container may conceal protected material; never replace it.
        if (is_array($current) || is_array($snapshot) || $policy->nestedProtection($path)) {
            return ['ok' => false, 'value' => null];
        }

        if (! $exists && $snapshot === null) {
            // Explicit null in the snapshot is distinct from absence, and safe for a plain scalar key.
            return ['ok' => true, 'value' => null];
        }

        return ['ok' => true, 'value' => $snapshot];
    }
}
