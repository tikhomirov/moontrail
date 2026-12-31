<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Activity\DatabaseActivityQuery;
use MoonShine\MoonTrail\Activity\SpatieActivityQuery;
use MoonShine\MoonTrail\Contracts\ActivityCacheNamespace;
use MoonShine\MoonTrail\Versioning\VersionStore;
use Throwable;

/** Raw activity cache identity. AuthorizedActivityRead deliberately never uses this. */
final class ActivityCacheScope
{
    /**
     * @template TValue
     *
     * @param Closure(): Model $model
     * @param array<string,mixed> $parameters
     * @param Closure(): TValue $compute
     * @return TValue|null
     */
    public static function remember(Closure $model, string $backend, string $kind, array $parameters, int $fresh, int $stale, Closure $compute): mixed
    {
        $capture = static fn (): ?string => self::key($model(), $backend, $kind, $parameters);
        $key = $capture();

        return $key === null ? $compute() : FlexibleCache::rememberWithLock($key, $fresh, $stale, $compute, static fn (): bool => $capture() === $key);
    }

    /** @param array<string,mixed> $parameters */
    public static function key(Model $model, string $backend, string $kind, array $parameters): ?string
    {
        if (! in_array($backend, [DatabaseActivityQuery::class, SpatieActivityQuery::class], true) || ! app()->bound(ActivityCacheNamespace::class)) {
            return null;
        }

        try {
            $connection = $model->getConnection();

            // No shared entries for transaction snapshots, in-memory stores or independently routed replica reads.
            if ($connection->transactionLevel() > 0 || $connection->getPdo()->inTransaction() || $connection->getReadPdo() !== $connection->getPdo()
                || ($connection->getDriverName() === 'sqlite' && ($connection->getDatabaseName() === ':memory:' || str_contains($connection->getDatabaseName(), 'mode=memory')))) {
                return null;
            }
            $revision = app(ActivityCacheNamespace::class)->revision($model);

            if ($revision === null || $revision === '' || mb_strlen($revision) > 1024) {
                return null;
            }
            $origin = VersionStore::origin($connection);
            $store = null;

            if ($connection->getSchemaBuilder()->hasTable('moontrail_version_store')) {
                $row = $connection->table('moontrail_version_store')->where('id', 1)->useWritePdo()->first();

                if ($row === null || (int) $row->ready !== 1 || $row->origin_digest !== $origin || ! is_string($row->store_uuid) || ! is_string($row->epoch) || $row->epoch === '') {
                    return null;
                }
                $store = [$row->store_uuid, $row->epoch];
            }
            $file = null;

            if ($connection->getDriverName() === 'sqlite') {
                $path = realpath($connection->getDatabaseName());

                if ($path === false) {
                    return null;
                }
                clearstatcache(true, $path);
                $stat = stat($path);

                if ($stat === false) {
                    return null;
                }
                $file = [$stat['dev'], $stat['ino']];
            }

            return 'moontrail:raw:' . hash('sha256', json_encode([
                $backend, $kind, $model::class, $model->getTable(), $connection->getName(), $origin, $file, $store,
                $revision, ActivityRuntime::current()->resolvedDriver, config('activitylog.activity_model'), ActivityRuntime::current()->configuredActivityModel,
                MoonTrailConfig::isolatedLogNames(), MoonTrailConfig::searchInJson(), config('moontrail.ui.stats_cache'),
                config('moontrail.ui.count_cache'), config('moontrail.filter_options.cache'), date_default_timezone_get(), $parameters,
            ], JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            return null;
        }
    }
}
