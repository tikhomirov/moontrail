#!/bin/sh
# Shared real PostgreSQL and Redis probe sequence.
set -eu
probe() { php tests/integration/cache-runtime-probe.php "$@"; }
probe pg
pids=''
for n in 1 2 3 4; do probe redis-worker & pids="$pids $!"; done
printf 'Physical Redis cold worker PIDs:%s\n' "$pids"
for pid in $pids; do wait "$pid"; done
probe redis-check
probe redis-late & pid=$!
printf 'Physical Redis expired-owner worker PID: %s\n' "$pid"
probe redis-fence
wait "$pid"
probe redis-fence-check
