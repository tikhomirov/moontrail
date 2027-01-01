#!/bin/sh
# Fresh exact installed package roundtrip and physical regression (no host database).
set -eu
fixtures=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
dist=$(realpath "${1:?candidate dist}")
driver=${2:?driver}
backend=${3:?backend}
evidence=${4:?fresh evidence directory}
redis_mode=${5:-no}
case "$redis_mode" in no|yes) ;; *) exit 2 ;; esac
[ "$redis_mode" != yes ] || { [ "$driver" = pgsql ] && [ "$backend" = spatie ]; }
case "$driver" in sqlite|mysql|pgsql) ;; *) exit 2 ;; esac
case "$backend" in database|spatie) ;; *) exit 2 ;; esac
[ ! -e "$evidence" ]; mkdir -m 700 "$evidence"
image=$(docker image inspect --format '{{.Id}}' "${MOONTRAIL_DB_REDIS_PHP_IMAGE:?Set the pinned test image via the CI runtime build}")
[ -n "$image" ]
redis_image=$(docker image inspect --format '{{.Id}}' "${MOONTRAIL_REDIS_IMAGE:-redis:7-alpine}")
db_image=none
if [ "$driver" = mysql ]; then db_image=$(docker image inspect --format '{{.Id}}' "${MOONTRAIL_MYSQL_IMAGE:-mysql:8.0}"); fi
if [ "$driver" = pgsql ]; then db_image=$(docker image inspect --format '{{.Id}}' "${MOONTRAIL_PGSQL_IMAGE:-postgres:alpine}"); fi
work=$(mktemp -d /tmp/moontrail-q1e-XXXXXX)
nonce=$(basename "$work")
name="$nonce"
primary="$name-primary"
recovery="$name-regression"
phase=initialization
case "$backend" in
 database) framework=12.78.0; skeleton=v12.12.2; spatie=null ;;
 spatie) framework=13.50.0; skeleton=v13.11.0; spatie='"4.12.3"' ;;
esac
printf '{"id":"q1e-%s-%s","php":"8.3","framework":"%s","skeleton":"%s","adapter":"headless","adapter_version":null,"spatie_version":%s}\n' "$driver" "$backend" "$framework" "$skeleton" "$spatie" > "$work/lane.json"
cp "$work/lane.json" "$evidence/lane.json"
cleanup_db() {
    label=$1
    db="$label-db"; net="$label-net"
    owner=$(docker inspect --format '{{ index .Config.Labels "moontrail.q1e.fixture" }}' "$db" 2>/dev/null || true)
    if [ "$owner" = "$nonce" ]; then docker rm -f "$db" >/dev/null 2>&1 || true; fi
    owner=$(docker network inspect --format '{{ index .Labels "moontrail.q1e.fixture" }}' "$net" 2>/dev/null || true)
    if [ "$owner" = "$nonce" ]; then docker network rm "$net" >/dev/null 2>&1 || true; fi
}
stop_redis() {
    redis="$primary-redis"
    owner=$(docker inspect --format '{{ index .Config.Labels "moontrail.q1e.fixture" }}' "$redis" 2>/dev/null || true)
    if [ "$owner" = "$nonce" ]; then docker rm -f "$redis" >/dev/null 2>&1 || true; fi
}
cleanup() {
    rc=$?
    if [ "$rc" -ne 0 ]; then
        if [ ! -f "$evidence/failure.json" ]; then printf '{"phase":"%s","exit":%s}\n' "$phase" "$rc" > "$evidence/failure.json"; fi
        echo "FAIL phase=$phase rc=$rc"
    fi
    owner=$(docker inspect --format '{{ index .Config.Labels "moontrail.q1e.fixture" }}' "$name-app" 2>/dev/null || true)
    if [ "$owner" = "$nonce" ]; then docker rm -f "$name-app" >/dev/null 2>&1 || true; fi
    stop_redis
    cleanup_db "$recovery"
    cleanup_db "$primary"
    rm -rf -- "$work"
}
trap cleanup EXIT HUP INT TERM
run_app() {
    dir=$1; net=$2; shift 2
    docker run --rm --name "$name-app" --label "moontrail.q1e.fixture=$nonce" --network "$net" --read-only --tmpfs /tmp:rw,nosuid,nodev,size=128m --cap-drop ALL --security-opt no-new-privileges -u "$(id -u):$(id -g)" -v "$dist:/dist:ro" -v "$fixtures:/fixtures:ro" -v "$fixtures/..:/integration:ro" -v "$fixtures/../../database/migrations:/test-migrations:ro" -v "$dir:/work:rw" -v "$dir/lane.json:/lane.json:ro" --entrypoint sh "$image" "$@"
}
db_net() {
    if [ "$driver" = sqlite ]; then printf none; else printf '%s-net' "$1"; fi
}
start_db() {
    label=$1; [ "$driver" != sqlite ] || return 0
    net="$label-net"; db="$label-db"
    docker network create --internal --label "moontrail.q1e.fixture=$nonce" "$net" >/dev/null
    if [ "$driver" = mysql ]; then
        docker run -d --name "$db" --label "moontrail.q1e.fixture=$nonce" --network "$net" --network-alias probe-db --tmpfs /var/lib/mysql:rw,size=768m -e MYSQL_ROOT_PASSWORD=synthetic-root-password -e MYSQL_DATABASE=probe -e MYSQL_USER=probe -e MYSQL_PASSWORD=synthetic-probe-password "$db_image" >/dev/null
        i=0
        until docker exec "$db" sh -c 'export MYSQL_PWD="$MYSQL_PASSWORD"; mysql -h127.0.0.1 -uprobe probe -e "SELECT 1"' >/dev/null 2>&1; do i=$((i+1)); [ "$i" -lt 100 ]; sleep 1; done
    else
        docker run -d --name "$db" --label "moontrail.q1e.fixture=$nonce" --network "$net" --network-alias probe-db --tmpfs /var/lib/postgresql:rw,size=768m -e PGDATA=/var/lib/postgresql/data -e POSTGRES_DB=probe -e POSTGRES_USER=probe -e POSTGRES_PASSWORD=synthetic-probe-password "$db_image" >/dev/null
        i=0
        until docker exec "$db" sh -c 'export PGPASSWORD="$POSTGRES_PASSWORD"; psql -h127.0.0.1 -U probe -d probe -c "SELECT 1"' >/dev/null 2>&1; do i=$((i+1)); [ "$i" -lt 100 ]; sleep 1; done
    fi
}

start_redis() {
    docker run -d --name "$primary-redis" --label "moontrail.q1e.fixture=$nonce" --network "$primary-net" --network-alias probe-redis --tmpfs /data:rw,size=128m "$redis_image" redis-server --save '' --appendonly no >/dev/null
    i=0; until docker exec "$primary-redis" redis-cli ping | grep -Fx PONG >/dev/null; do i=$((i+1)); [ "$i" -lt 100 ]; sleep 1; done
}
phase=dependency-preparation
run_app "$work" bridge /fixtures/prepare-dist-consumer.sh "$skeleton"
[ -f "$work/prep.passed" ]
phase=fresh-installed-package
start_db "$primary"
primary_net=$(db_net "$primary")
if [ "$redis_mode" = yes ]; then start_redis; fi
run_app "$work" "$primary_net" /fixtures/roundtrip/setup.sh "$driver" "$backend" "$redis_mode"
[ -f "$work/roundtrip.passed" ]
for evidence_file in fresh-roundtrip atomic-failure retention-restart invalid-prune custom-prune; do [ -f "$work/$evidence_file.json" ]; cp "$work/$evidence_file.json" "$evidence/"; done
if [ "$redis_mode" = yes ]; then
    [ -f "$work/redis-app.json" ]; cp "$work/redis-app.json" "$evidence/"
    phase=installed-real-cache-regression
    run_app "$work" "$primary_net" -c 'set -e; cd /work/app; php /fixtures/verify-dist.php; mkdir -p tests/integration; cp /integration/cache-runtime-probe.php /integration/exercise-cache-runtime.sh tests/integration/; sh tests/integration/exercise-cache-runtime.sh; printf PASS > /work/cache-probe.passed'
    [ -f "$work/cache-probe.passed" ]; cp "$work/cache-probe.passed" "$evidence/"
fi
stop_redis; cleanup_db "$primary"
if [ "$backend" = spatie ] && [ "$redis_mode" = no ]; then
    # Separate empty physical DB, not the fresh actual app. Same exact installed
    # vendor package and stock Spatie, unchanged probe sequence from prior stages.
    phase=installed-physical-ledger-regression
    start_db "$recovery"
    run_app "$work" "$(db_net "$recovery")" -c 'set -e; cd /work/app; php /fixtures/verify-dist.php; mkdir -p tests/integration tests/database/migrations; cp /integration/version-ledger-probe.php /integration/exercise-version-ledger.sh tests/integration/; cp /test-migrations/2024_01_01_000000_create_activity_log_table.php tests/database/migrations/; export PROBE_DRIVER="$1"; sh tests/integration/exercise-version-ledger.sh; printf PASS > /work/ledger-probe.passed' sh "$driver"
    [ -f "$work/ledger-probe.passed" ]; cp "$work/ledger-probe.passed" "$evidence/"
    cleanup_db "$recovery"
fi
phase=final-evidence
cp "$work/app/composer.lock" "$evidence/consumer.lock"
cp "$work/audit.json" "$work/skeleton-metadata.json" "$dist/manifest.json" "$evidence/"
printf '%s\n' "$image" > "$evidence/php-image.txt"
printf '%s\n' "$db_image" > "$evidence/db-image.txt"
if [ "$redis_mode" = yes ]; then printf '%s\n' "$redis_image" > "$evidence/redis-image.txt"; fi
printf 'PASS\n' > "$evidence/status.txt"
echo "PASS exact installed fresh roundtrip and physical regression $driver/$backend redis=$redis_mode"
