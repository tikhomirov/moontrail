#!/bin/sh
set -eu
root=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
vendor=${MOONTRAIL_VENDOR:?Set MOONTRAIL_VENDOR to installed test dependencies}
image=${MOONTRAIL_PROBE_IMAGE:?Set MOONTRAIL_PROBE_IMAGE to a pinned isolated PHP/PDO/Redis test image}
net="moontrail-c1a-probe-$$"
pg="moontrail-c1a-pg-$$"
redis="moontrail-c1a-redis-$$"
app="moontrail-cache-source-$$"
owner=${MOONTRAIL_SOURCE_RUN_ID:-moontrail-source-$$}
cleanup() {
    for fixture in "$app" "$pg" "$redis"; do
        current=$(docker inspect --format '{{ index .Config.Labels "moontrail.source.fixture" }}' "$fixture" 2>/dev/null || true)
        if [ "$current" = "$owner" ]; then docker rm -f "$fixture" >/dev/null 2>&1 || true; fi
    done
    current=$(docker network inspect --format '{{ index .Labels "moontrail.source.fixture" }}' "$net" 2>/dev/null || true)
    if [ "$current" = "$owner" ]; then docker network rm "$net" >/dev/null 2>&1 || true; fi
}
trap cleanup EXIT INT TERM
docker network create --internal --label "moontrail.source.fixture=$owner" "$net" >/dev/null
docker run -d --name "$pg" --label "moontrail.source.fixture=$owner" --network "$net" --network-alias probe-db --tmpfs /var/lib/postgresql:rw,size=768m -e PGDATA=/var/lib/postgresql/data -e POSTGRES_DB=probe -e POSTGRES_USER=probe -e POSTGRES_PASSWORD=synthetic-probe-password "${MOONTRAIL_PGSQL_IMAGE:-postgres:alpine}" >/dev/null
docker run -d --name "$redis" --label "moontrail.source.fixture=$owner" --network "$net" --network-alias probe-redis --tmpfs /data:rw,size=128m "${MOONTRAIL_REDIS_IMAGE:-redis:alpine}" redis-server --save '' --appendonly no >/dev/null
i=0; until docker exec "$pg" pg_isready -h127.0.0.1 -U probe -d probe >/dev/null 2>&1; do i=$((i+1)); test "$i" -lt 100; sleep 1; done
# Optional baseline overrides are read-only test snapshots containing just the relevant prior sources.
docker run --rm --name "$app" --label "moontrail.source.fixture=$owner" --network "$net" --read-only --tmpfs /tmp:rw,nosuid,nodev,size=256m --tmpfs /work:rw,nosuid,nodev,size=650m,mode=1777 --cap-drop ALL --security-opt no-new-privileges -u "$(id -u):$(id -g)" -v "$root:/source:ro" -v "$vendor:/vendor-source:ro" ${BASELINE_OVERRIDE:+-v "$BASELINE_OVERRIDE:/baseline:ro"} --entrypoint sh "$image" -c 'set -e; cp -a /source/src /source/tests /source/composer.json /work/; cp -a /vendor-source /work/vendor; cd /work; if [ -d /baseline ]; then cp /baseline/*.php src/Support/; fi; sh tests/integration/exercise-cache-runtime.sh'
