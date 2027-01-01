<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Fiber;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use MoonShine\MoonTrail\Versioning\VersionIdentity;
use MoonShine\MoonTrail\Versioning\VersionStore;
use WeakMap;

/** Execution-local trusted suspension. Model scopes are used by rollback, never process-wide. */
final class TrackingSuppression
{
    /** @var WeakMap<object,WeakMap<object,TrackingState>>|null */
    private static ?WeakMap $fibers = null;

    /** @var WeakMap<object,TrackingState>|null */
    private static ?WeakMap $main = null;

    public static function state(): TrackingState
    {
        $fiber = Fiber::getCurrent();
        $container = Container::getInstance();

        if (! $fiber instanceof Fiber) {
            self::$main ??= new WeakMap;

            return self::$main[$container] ??= new TrackingState;
        }
        self::$fibers ??= new WeakMap;

        if (! isset(self::$fibers[$fiber])) {
            /** @var WeakMap<object,TrackingState> $states */
            $states = new WeakMap;
            self::$fibers[$fiber] = $states;
        }
        $states = self::$fibers[$fiber];

        return $states[$container] ??= new TrackingState;
    }

    /**
     * @template TValue
     *
     * @param callable(): TValue $callback
     * @return TValue
     */
    public static function forModel(Model $model, callable $callback): mixed
    {
        $state = self::state();
        $store = new VersionStore;
        $connection = $store->connection($model);
        $identity = VersionIdentity::for($model);
        $key = self::key($connection, $identity->class, $identity->table, $identity->key);
        $entry = ['connection' => $connection, 'identity' => $identity, 'origin' => VersionStore::origin($connection), 'uuid' => $store->uuid($connection, current: $connection->transactionLevel() > 0)];
        $previous = $state->subjects[$key] ?? null;
        $state->subjects[$key] = $entry;

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                unset($state->subjects[$key]);
            } else {
                $state->subjects[$key] = $previous;
            }
        }
    }

    public static function suppresses(Model $model): bool
    {
        $state = self::state();

        if ($state->global) {
            return true;
        }

        if ($state->subjects === [] || $model->getKey() === null) {
            return false;
        }
        $rawKey = $model->getKey();

        if (! is_int($rawKey) && ! is_string($rawKey)) {
            return false;
        }
        // Avoid resolving/validating unrelated model identities while rollback is active.
        $entry = null;

        foreach ($state->subjects as $candidate) {
            $identity = $candidate['identity'];

            if ($identity->class === $model::class && $identity->table === $model->getTable() && $identity->key === (string) $rawKey && $candidate['connection'] === $model->getConnection()) {
                $entry = $candidate;
                break;
            }
        }

        if ($entry === null || $entry['identity'] != VersionIdentity::for($model, createdCapture: $model->wasRecentlyCreated)) {
            return false;
        }
        $connection = $entry['connection'];

        // A changed physical origin/ledger must not silently suppress another subject.
        return $entry['origin'] === VersionStore::origin($connection)
            && $entry['uuid'] === (new VersionStore)->uuid($connection, current: $connection->transactionLevel() > 0);
    }

    private static function key(Connection $connection, string $class, string $table, string $key): string
    {
        return hash('sha256', serialize([spl_object_id($connection), $class, $table, $key]));
    }
}
