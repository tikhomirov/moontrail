<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Support;

use Illuminate\Database\Connection;
use Throwable;

/** Notifications are not a second transaction and cannot turn a committed write into a reported failure. */
final class CommittedEvent
{
    public static function dispatch(Connection $connection, object $event): void
    {
        $callback = static function () use ($event): void {
            try {
                event($event);
            } catch (Throwable) {
                try {
                    app(MoonTrailLogger::class)->warning('committed_event_listener_failed', ['event' => $event::class]);
                } catch (Throwable) {
                    // The write is committed even if the notification or diagnostics fail.
                }
            }
        };

        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($callback);
        } else {
            $callback();
        }
    }
}
