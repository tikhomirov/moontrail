<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** Synchronous refresh winner, coherent envelope and owner-fenced publication. */
final class FlexibleCache
{
    /**
     * @template TValue
     *
     * @param Closure(): TValue $compute
     * @return TValue|null
     */
    public static function remember(string $key, int $freshTtl, int $staleTtl, Closure $compute): mixed
    {
        return self::rememberWithLock($key, $freshTtl, $staleTtl, $compute);
    }

    /**
     * @template TValue
     *
     * @param Closure(): TValue $compute
     * @param (Closure(): bool)|null $current
     * @return TValue|null
     */
    public static function rememberWithLock(string $key, int $freshTtl, int $staleTtl, Closure $compute, ?Closure $current = null): mixed
    {
        $fresh = max(1, $freshTtl);
        // Laravel 11.0–11.15 retain a fresh TTL only, without synthetic SWR behavior.
        $stale = self::supportsFlexible() ? max($fresh, $staleTtl) : $fresh;
        $lease = 120;
        $key = 'moontrail:envelope:{' . hash('sha256', $key) . '}';
        $owner = bin2hex(random_bytes(24));

        $uncached = static function () use ($compute, $current): mixed {
            if (! self::valid($current)) {
                return null;
            }
            $result = $compute();

            return self::valid($current) ? $result : null;
        };

        try {
            $store = Cache::getStore();
        } catch (Throwable) {
            return $uncached();
        }

        // Unsupported shared drivers cannot prove atomic owner+publication fencing.
        if ($store::class !== ArrayStore::class && $store::class !== RedisStore::class) {
            return $uncached();
        }

        try {
            $cached = self::read($store, $key);

            if ($cached !== null && $cached['fresh_until'] > self::now()) {
                return self::valid($current) ? $cached['value'] : null;
            }
            $owned = self::acquire($store, $key, $owner, $lease);

            if (! $owned) {
                // Stale readers do not wait. Cold readers wait at most 500 ms;
                // an exhausted wait returns unavailable rather than starting duplicate work.
                if ($cached !== null && $cached['stale_until'] > self::now()) {
                    return self::valid($current) ? $cached['value'] : null;
                }
                $deadline = hrtime(true) + 500_000_000;

                do {
                    usleep(25_000);
                    $cached = self::read($store, $key);

                    if ($cached !== null && $cached['stale_until'] > self::now()) {
                        return self::valid($current) ? $cached['value'] : null;
                    }
                } while (hrtime(true) < $deadline);

                return null;
            }
        } catch (Throwable) {
            // Cache errors are separate from compute errors: run compute exactly once.
            return $uncached();
        }

        try {
            // Another owner may have published between initial read and lease acquisition.
            try {
                $cached = self::read($store, $key);
            } catch (Throwable) {
                $cached = null;
            }

            if ($cached !== null && $cached['fresh_until'] > self::now()) {
                return self::valid($current) ? $cached['value'] : null;
            }

            if (! self::valid($current)) {
                return null;
            }
            $value = $compute();

            if (! self::valid($current)) {
                return null;
            }

            if ($value === null) {
                return $cached !== null && $cached['stale_until'] > self::now() ? $cached['value'] : null;
            }
            $now = self::now();
            $entry = ['computed_at' => $now, 'fresh_until' => $now + $fresh, 'stale_until' => $now + $stale, 'value' => $value];

            try {
                if (! self::publish($store, $key, $owner, $entry, $stale)) {
                    $newer = self::read($store, $key);

                    return self::valid($current) ? ($newer['value'] ?? $value) : null;
                }
            } catch (Throwable) {
                // Publication failure must not recompute or restamp stale data.
            }

            return $value;
        } finally {
            try {
                self::release($store, $key, $owner);
            } catch (Throwable) {
                // The bounded lease expires; do not mask an original compute failure.
            }
        }
    }

    /** @return array{computed_at:int,fresh_until:int,stale_until:int,value:mixed}|null */
    private static function read(ArrayStore|RedisStore $store, string $key): ?array
    {
        $raw = $store instanceof RedisStore
            ? self::redis($store)->eval("return redis.call('GET', KEYS[1])", 1, $store->getPrefix() . $key . ':entry')
            : $store->get($key . ':entry');
        $entry = is_string($raw) ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : null;

        if (! is_array($entry) || ! isset($entry['computed_at'], $entry['fresh_until'], $entry['stale_until'], $entry['value'])
            || ! is_int($entry['computed_at']) || ! is_int($entry['fresh_until']) || ! is_int($entry['stale_until'])
            || $entry['computed_at'] > $entry['fresh_until'] || $entry['fresh_until'] > $entry['stale_until'] || $entry['stale_until'] <= self::now()) {
            return null;
        }

        return $entry;
    }

    private static function acquire(ArrayStore|RedisStore $store, string $key, string $owner, int $seconds): bool
    {
        if ($store instanceof RedisStore) {
            return self::redis($store)->eval("if redis.call('SET', KEYS[1], ARGV[1], 'EX', ARGV[2], 'NX') then return 1 else return 0 end", 1, $store->getPrefix() . $key . ':lease', $owner, $seconds) === 1;
        }

        // The exact in-process ArrayStore has no asynchronous I/O or callbacks.
        return $store->get($key . ':lease') === null && $store->put($key . ':lease', $owner, $seconds);
    }

    /** @param array{computed_at:int,fresh_until:int,stale_until:int,value:mixed} $entry */
    private static function publish(ArrayStore|RedisStore $store, string $key, string $owner, array $entry, int $ttl): bool
    {
        $encoded = json_encode($entry, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        if (json_decode($encoded, true, 512, JSON_THROW_ON_ERROR) !== $entry) {
            // Raw cache payloads must retain their exact JSON scalar/array type.
            return false;
        }

        if ($store instanceof RedisStore) {
            // Both keys share a cluster slot; compare owner and publish in one atomic operation.
            return self::redis($store)->eval("if redis.call('GET', KEYS[1]) ~= ARGV[1] then return 0 end; redis.call('SETEX', KEYS[2], ARGV[2], ARGV[3]); return 1", 2, $store->getPrefix() . $key . ':lease', $store->getPrefix() . $key . ':entry', $owner, $ttl, $encoded) === 1;
        }

        return $store->get($key . ':lease') === $owner && $store->put($key . ':entry', $encoded, $ttl);
    }

    private static function release(ArrayStore|RedisStore $store, string $key, string $owner): void
    {
        if ($store instanceof RedisStore) {
            self::redis($store)->eval("if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) end; return 0", 1, $store->getPrefix() . $key . ':lease', $owner);
        } elseif ($store->get($key . ':lease') === $owner) {
            $store->forget($key . ':lease');
        }
    }

    /**
     * @param (Closure(): bool)|null $current
     *
     * @phpstan-impure Scope callbacks intentionally recheck mutable host context.
     */
    private static function valid(?Closure $current): bool
    {
        try {
            return ! $current instanceof Closure || $current();
        } catch (Throwable) {
            return false;
        }
    }

    private static function redis(RedisStore $store): PhpRedisConnection|PredisConnection
    {
        $connection = $store->connection();

        if (! $connection instanceof PhpRedisConnection && ! $connection instanceof PredisConnection) {
            throw new RuntimeException('Unsupported Redis cache connection.');
        }

        return $connection;
    }

    private static function now(): int
    {
        return Carbon::now()->getTimestamp();
    }

    private static function supportsFlexible(): bool
    {
        // @phpstan-ignore function.alreadyNarrowedType
        return method_exists(Repository::class, 'flexible');
    }
}
