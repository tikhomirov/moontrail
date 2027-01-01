<?php

declare(strict_types=1);

use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Facade;
use MoonShine\MoonTrail\Support\FlexibleCache;
use MoonShine\MoonTrail\Support\QueryGuard;

require __DIR__ . '/../../vendor/autoload.php';

final class TimeoutProbeModel extends Model
{
    protected $connection = 'guarded';

    protected $table = 'probe_subjects';
}

$app = new Container;
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance('config', new Repository);
$mode = $argv[1] ?? '';

if ($mode === 'pg') {
    $settings = ['driver' => 'pgsql', 'host' => 'probe-db', 'port' => 5432, 'database' => 'probe', 'username' => 'probe', 'password' => 'synthetic-probe-password', 'charset' => 'utf8', 'prefix' => ''];
    $capsule = new Manager($app);
    // Deliberately different default DB. Two PDOs in the actual PostgreSQL connection.
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $capsule->addConnection(array_replace($settings, ['read' => ['host' => 'probe-db'], 'write' => ['host' => 'probe-db']]), 'guarded');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $app->instance('db', $capsule->getDatabaseManager());
    $app['config']->set('moontrail.ui.statement_timeout', 1);
    $connection = $capsule->getConnection('guarded');
    $write = $connection->getPdo();
    $read = $connection->getReadPdo();

    if ($read === $write) {
        throw new RuntimeException('No actual split PDO');
    }
    $write->exec("SET statement_timeout = '9s'");
    $read->exec("SET statement_timeout = '7s'");
    $query = TimeoutProbeModel::query();
    $guard = static function ($query, Closure $compute): mixed {
        // Baseline reproduction uses its old one-argument API.
        return (new ReflectionMethod(QueryGuard::class, 'withStatementTimeout'))->getNumberOfParameters() === 1
            ? QueryGuard::withStatementTimeout($compute)
            : QueryGuard::withStatementTimeout($query, $compute);
    };
    $readValue = $guard($query, static fn ($guarded = null): mixed => ($guarded?->getConnection() ?? $connection)->selectOne("select current_setting('statement_timeout') as value")->value);

    if ($readValue !== '1s' || $read->query("select current_setting('statement_timeout')")->fetchColumn() !== '7s' || $write->query("select current_setting('statement_timeout')")->fetchColumn() !== '9s') {
        throw new RuntimeException('Actual read PDO timeout not scoped/restored. Saw ' . $readValue);
    }
    $query->getQuery()->useWritePdo();
    $writeValue = $guard($query, static fn ($guarded = null): mixed => ($guarded?->getConnection() ?? $connection)->selectOne("select current_setting('statement_timeout') as value", [], false)->value);

    if ($writeValue !== '1s' || $write->query("select current_setting('statement_timeout')")->fetchColumn() !== '9s') {
        throw new RuntimeException('Explicit write PDO timeout not restored.');
    }
    $connection->beginTransaction();
    $connection->statement("SET LOCAL statement_timeout = '5s'");
    $query = TimeoutProbeModel::query();
    $calls = 0;
    $before = microtime(true);

    try {
        $guard($query, static function ($guarded = null) use ($connection, &$calls): void {
            $calls++;
            ($guarded?->getConnection() ?? $connection)->select('SELECT pg_sleep(3)');
        });

        throw new LogicException('Expected SQL timeout');
    } catch (QueryException $e) {
        if ((string) $e->getCode() !== '57014') {
            throw $e;
        }
    }

    if ($calls !== 1 || microtime(true) - $before > 2.7 || $connection->transactionLevel() !== 1 || $connection->selectOne("select current_setting('statement_timeout') as value")->value !== '5s') {
        throw new RuntimeException('Host transaction poisoned or timeout retried.');
    }
    $nested = $guard($query, static function ($guarded = null) use ($guard, $query, $connection): array {
        $active = $guarded?->getConnection() ?? $connection;
        $active->statement("SET LOCAL statement_timeout = '3s'");
        $value = $guard($query, static fn ($guarded = null): mixed => ($guarded?->getConnection() ?? $connection)->selectOne("select current_setting('statement_timeout') as value")->value);

        return [$value, $active->selectOne("select current_setting('statement_timeout') as value")->value];
    });

    if ($nested !== ['1s', '3s'] || $connection->selectOne("select current_setting('statement_timeout') as value")->value !== '5s') {
        throw new RuntimeException('Nested timeout not restored.');
    }
    $connection->rollBack();

    if ($write->query("select current_setting('statement_timeout')")->fetchColumn() !== '9s') {
        throw new RuntimeException('Session timeout reset after host rollback.');
    }
    // Prove no Laravel lost-connection retry can execute on a fresh, unguarded PDO.
    $write->exec('CREATE SEQUENCE moontrail_guard_retry');
    $pid = (int) $read->query('SELECT pg_backend_pid()')->fetchColumn();
    $reconnects = 0;
    $connection->setReconnector(static function ($selected) use (&$reconnects, $settings): void {
        $reconnects++;
        $replacement = new PDO('pgsql:host=' . $settings['host'] . ';port=' . $settings['port'] . ';dbname=' . $settings['database'], $settings['username'], $settings['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $selected->setReadPdo($replacement);
    });
    $failed = false;
    $query = TimeoutProbeModel::query();

    try {
        $guard($query, static function ($guarded = null) use ($connection, $write, $pid): void {
            $active = $guarded === null ? $connection : $guarded->getConnection();
            $write->query('SELECT pg_terminate_backend(' . $pid . ')')->fetchColumn();
            usleep(100000);
            $active->selectOne("SELECT nextval('moontrail_guard_retry')");
        });
    } catch (Throwable) {
        $failed = true;
    }
    $sequence = $write->query('SELECT is_called FROM moontrail_guard_retry')->fetchColumn();

    if (! $failed || $reconnects !== 0 || ! in_array($sequence, [false, 'f', 0, '0'], true)) {
        throw new RuntimeException('Guarded SELECT retried on replacement PDO: reconnects=' . $reconnects . ', sequence=' . var_export($sequence, true));
    }

    // Independent later queries on the original connection still have the host's normal reconnector.
    if ((int) $connection->selectOne('SELECT 42 AS value')->value !== 42 || $reconnects !== 1) {
        throw new RuntimeException('Guard changed the host reconnect policy.');
    }
    echo "PASS pg: terminated synthetic read backend, no replacement reconnect or query execution; subsequent ordinary reconnect works.\n";
    echo "PASS pg: exact read/write PDO, existing timeout restored, timeout once, host tx usable, nested guard restored.\n";
    exit;
}

$app['config']->set('cache', ['default' => 'redis', 'prefix' => 'probe:', 'stores' => ['redis' => ['driver' => 'redis', 'connection' => 'default']]]);
$app->instance('redis', new RedisManager($app, 'phpredis', ['default' => ['host' => 'probe-redis', 'port' => 6379, 'database' => 0]]));
$app->instance('cache', new CacheManager($app));
$redis = $app['redis']->connection();

if ($mode === 'redis-worker') {
    $value = FlexibleCache::rememberWithLock('cold', 10, 30, static function () use ($redis): int {
        $redis->incr('cold-computations');
        usleep(150000);

        return 7;
    });

    if ($value !== 7) {
        throw new RuntimeException('Concurrent cold worker did not observe value');
    }
    exit;
}

if ($mode === 'redis-late') {
    $value = FlexibleCache::rememberWithLock('late', 10, 30, static function () use ($redis): string {
        $redis->set('late-started', 'yes');
        $deadline = microtime(true) + 10;

        while ($redis->get('late-release') !== 'yes' && microtime(true) < $deadline) {
            usleep(20000);
        }

        return 'stale-worker';
    });

    if ($value !== 'new-winner') {
        throw new RuntimeException('Expired owner did not observe newer published result');
    }
    exit;
}

if ($mode === 'redis-check') {
    if ((int) $redis->get('cold-computations') !== 1) {
        throw new RuntimeException('Duplicate cold computation');
    }
    $value = FlexibleCache::rememberWithLock('fresh-stale', 1, 4, static fn (): int => 0);
    sleep(2);
    $refreshed = FlexibleCache::rememberWithLock('fresh-stale', 1, 4, static fn (): int => 9);

    if ($value !== 0 || $refreshed !== 9) {
        throw new RuntimeException('Stale value restamped or zero lost');
    }
    sleep(2);

    if (FlexibleCache::rememberWithLock('fresh-stale', 1, 4, static fn (): null => null) !== 9) {
        throw new RuntimeException('Failed refresh lost stale value prematurely');
    }
    sleep(3);

    if (FlexibleCache::rememberWithLock('fresh-stale', 1, 4, static fn (): null => null) !== null) {
        throw new RuntimeException('Hard expiry extended by failed refresh');
    }
    $calls = 0;

    try {
        FlexibleCache::rememberWithLock('throw', 1, 4, static function () use (&$calls): never {
            $calls++;

            throw new RuntimeException('synthetic');
        });

        throw new LogicException('Exception swallowed');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'synthetic' || $calls !== 1) {
            throw $error;
        }
    }

    if (FlexibleCache::rememberWithLock('empty', 5, 10, static fn (): array => []) !== [] || FlexibleCache::rememberWithLock('empty', 5, 10, static fn (): array => ['wrong']) !== []) {
        throw new RuntimeException('Empty result not cached');
    }
    $blocked = 'probe:moontrail:envelope:{' . hash('sha256', 'blocked') . '}:lease';
    $redis->setex($blocked, 5, 'other-owner');
    $start = microtime(true);

    if (FlexibleCache::rememberWithLock('blocked', 1, 2, static fn (): never => throw new LogicException('Duplicate blocked compute')) !== null || microtime(true) - $start > 1.5 || $redis->get($blocked) !== 'other-owner') {
        throw new RuntimeException('Cold wait was not bounded or released another owner');
    }
    echo "PASS redis: real concurrent cold workers, stale recompute, failure no restamp, hard expiry, zero/empty, exception once, bounded wait.\n";
    exit;
}

if ($mode === 'redis-fence') {
    $deadline = microtime(true) + 10;

    while ($redis->get('late-started') !== 'yes' && microtime(true) < $deadline) {
        usleep(20000);
    }
    // Expire the original Redis lease, rather than waiting 120 seconds.
    $lease = 'probe:moontrail:envelope:{' . hash('sha256', 'late') . '}:lease';

    if ($redis->expire($lease, 1) !== true) {
        throw new RuntimeException('No late worker lease');
    }
    sleep(2);

    if (FlexibleCache::rememberWithLock('late', 10, 30, static fn (): string => 'new-winner') !== 'new-winner') {
        throw new RuntimeException('New owner failed');
    }
    $redis->set('late-release', 'yes');
    exit;
}

if ($mode === 'redis-fence-check') {
    if (FlexibleCache::rememberWithLock('late', 10, 30, static fn (): string => 'wrong') !== 'new-winner') {
        throw new RuntimeException('Expired lease overwrote newer entry');
    }
    echo "PASS redis: expired owner cannot overwrite later publication; owner-only release.\n";
    exit;
}

throw new RuntimeException('Unknown synthetic probe mode');
