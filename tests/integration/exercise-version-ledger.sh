#!/bin/sh
# Shared exact physical probe sequence; invoke in a dedicated fixture workdir.
set -eu
probe() { php tests/integration/version-ledger-probe.php "$@"; }
touch /tmp/probe.sqlite
workers() {
    pids=''
    for i in 1 2 3 4 5 6; do
        probe append > "/tmp/worker-$i.out" 2>&1 & pids="$pids $!"
    done
    if [ "$1" = prune ]; then
        probe prune > /tmp/prune.out 2>&1 & pids="$pids $!"
    fi
    printf 'Physical independent worker PIDs:%s\n' "$pids"
    rc=0
    for pid in $pids; do wait "$pid" || rc=1; done
    cat /tmp/worker-*.out
    if [ "$1" = prune ]; then cat /tmp/prune.out; fi
    test "$rc" = 0
}
probe init
workers no
probe check 6
workers prune
probe check-concurrent 13
probe init-legacy
workers no
probe check 9
probe manifest > /tmp/probe-manifest.json
if [ "$PROBE_DRIVER" = sqlite ]; then
    cp /tmp/probe.sqlite /tmp/probe-backup.sqlite
    cp /tmp/probe-backup.sqlite /tmp/probe.sqlite
fi
probe restore-epoch
if [ "$PROBE_DRIVER" = mysql ]; then
    probe init-reset
    probe rr-a > /tmp/rr-a.out 2>&1 & a=$!
    probe rr-b
    rc=0
    wait "$a" || rc=1
    cat /tmp/rr-a.out
    test "$rc" = 0
fi
probe init-reset
probe rollback-prepare
probe rollback-race >/tmp/rollback-a.out 2>&1 & a=$!
probe rollback-race >/tmp/rollback-b.out 2>&1 & b=$!
printf 'Physical rollback worker PIDs: %s %s\n' "$a" "$b"
rc=0
wait "$a" || rc=1
wait "$b" || rc=1
cat /tmp/rollback-a.out /tmp/rollback-b.out
test "$rc" = 0
test "$(cat /tmp/rollback-a.out /tmp/rollback-b.out | grep -c '^SUCCESS$')" = 1
probe rollback-check
for backend in database spatie; do
    probe init-reset
    probe provenance-update "$backend" first >/tmp/provenance-a.out 2>&1 & a=$!
    probe provenance-update "$backend" second >/tmp/provenance-b.out 2>&1 & b=$!
    printf 'Physical %s activity worker PIDs: %s %s\n' "$backend" "$a" "$b"
    rc=0
    wait "$a" || rc=1
    wait "$b" || rc=1
    cat /tmp/provenance-a.out /tmp/provenance-b.out
    test "$rc" = 0
    probe provenance-check "$backend"
done
probe init-reset
probe provenance-update database native
probe provenance-update spatie stock
for backend in database spatie none auto; do probe runtime-switch-check "$backend"; done
probe widen-legacy
probe mixed-init
probe verified-relations
probe mixed-check database
probe mixed-check spatie
probe init-reset
probe provenance-update database native
probe widen-reject
for morph in uuid ulid; do
    probe "init-$morph"
    probe mixed-init
    if [ "$morph" = uuid ]; then
        probe mixed-check database decimal
        probe mixed-check spatie decimal
    else
        probe mixed-check database ulid
        probe mixed-check spatie uuid
    fi
done
