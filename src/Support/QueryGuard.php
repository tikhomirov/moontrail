<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use MoonShine\MoonTrail\Exceptions\QueryGuardStateException;
use PDO;
use RuntimeException;
use Throwable;

/** PostgreSQL timeout on the exact PDO used by the guarded query. */
final class QueryGuard
{
    /**
     * @template TValue
     * @template TModel of Model
     *
     * @param Builder<TModel>|QueryBuilder $query
     * @param Closure(QueryBuilder): TValue $compute
     * @return TValue
     */
    public static function withStatementTimeout(Builder|QueryBuilder $query, Closure $compute): mixed
    {
        $seconds = MoonTrailConfig::statementTimeoutSeconds();
        $actual = $query instanceof Builder ? $query->getQuery() : $query;
        $connection = $actual->getConnection();

        if (! $connection instanceof Connection) {
            throw new QueryGuardStateException('Unsupported query connection.');
        }

        if ($seconds <= 0 || $connection->getDriverName() !== 'pgsql') {
            return $compute($actual);
        }
        $pdo = $actual->useWritePdo ? $connection->getPdo() : $connection->getReadPdo();
        $outer = $pdo->inTransaction();

        if ($connection->transactionLevel() > 0 && ! $outer) {
            self::stateFailure('Host query transaction is unavailable.');
        }
        // Laravel may retry a lost SELECT when its own transaction counter is zero,
        // even inside a direct PDO transaction. Pin the already chosen physical PDO
        // to an invocation-local clone. Never replace the host's reconnector/PDO or
        // transaction state, and never let this query reconnect onto an unguarded PDO.
        $pinned = clone $connection;
        $pinned->setPdo($pdo)->setReadPdo($pdo);
        $pinned->unsetTransactionManager();
        $pinned->setReconnector(static function (): never {
            self::stateFailure('Guarded query connection was lost.');
        });
        $actual = clone $actual;
        $actual->connection = $pinned;
        $savepoint = 'moontrail_' . bin2hex(random_bytes(12));

        // Never run unguarded inside a transaction whose savepoint could not be established.
        try {
            if ($outer) {
                self::exec($pdo, 'SAVEPOINT ' . $savepoint);
            } elseif (! $pdo->beginTransaction()) {
                throw new RuntimeException('Unable to establish query timeout scope.');
            }
        } catch (Throwable) {
            self::stateFailure('Unable to establish query timeout scope.');
        }

        try {
            $statement = $pdo->query("SELECT current_setting('statement_timeout')");
            $previous = $statement === false ? false : $statement->fetchColumn();

            if (! is_string($previous)) {
                throw new RuntimeException('Unable to capture query timeout.');
            }
            self::exec($pdo, "SET LOCAL statement_timeout = '{$seconds}s'");
        } catch (Throwable) {
            self::rollback($pdo, $outer, $savepoint);

            // SET unavailable: restored the previous transaction state, compute once.
            return $compute($actual);
        }

        try {
            $value = $compute($actual);

            if ($outer) {
                $restore = $pdo->prepare("SELECT set_config('statement_timeout', :previous, true)");

                if ($restore === false || ! $restore->execute(['previous' => $previous])) {
                    throw new RuntimeException('Unable to restore query timeout.');
                }
                self::exec($pdo, 'RELEASE SAVEPOINT ' . $savepoint);
            } elseif (! $pdo->commit()) {
                throw new RuntimeException('Unable to finish query timeout scope.');
            }

            return $value;
        } catch (Throwable $failure) {
            self::rollback($pdo, $outer, $savepoint);

            throw $failure;
        }
    }

    private static function rollback(PDO $pdo, bool $outer, string $savepoint): void
    {
        try {
            if ($outer) {
                self::exec($pdo, 'ROLLBACK TO SAVEPOINT ' . $savepoint);
                self::exec($pdo, 'RELEASE SAVEPOINT ' . $savepoint);
            } elseif ($pdo->inTransaction() && ! $pdo->rollBack()) {
                throw new RuntimeException('Unable to restore query transaction.');
            }
        } catch (Throwable) {
            self::stateFailure('Unable to restore query transaction.');
        }
    }

    private static function stateFailure(string $message): never
    {
        // Do not chain raw connection or PDO errors into diagnostics.
        throw new QueryGuardStateException($message);
    }

    private static function exec(PDO $pdo, string $sql): void
    {
        if ($pdo->exec($sql) === false) {
            throw new RuntimeException('Unable to manage query timeout scope.');
        }
    }
}
