#!/bin/sh
set -eu
fixtures=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
dist=$(realpath "${1:?dist}")
image=$(docker image inspect --format '{{.Id}}' "${2:?image}")
skeleton=${3:?skeleton}
evidence=${4:?fresh evidence directory}
lane=$(realpath "${5:?lane.json}")
tools=$(realpath "${6:?isolated browser tools}")
cache=${7:-}
chrome=${MOONTRAIL_CHROME:-/usr/bin/google-chrome}
[ -x "$chrome" ]
[ ! -e "$evidence" ]
work=$(mktemp -d)
nonce=$(basename "$work")
name="moontrail-q1c-$nonce"
network="$name-net"
phase=dependency-preparation
cleanup() {
    rc=$?
    if [ "$rc" -ne 0 ]; then
        mkdir -p -m 700 "$evidence"
        server_errors=0
        if [ -f "$work/server.log" ]; then server_errors=$(grep -Ec 'ERROR:|Fatal error|Uncaught' "$work/server.log" || true); fi
        if [ ! -f "$evidence/failure.json" ]; then printf '{"phase":"%s","exit":%s,"server_error_count":%s}\n' "$phase" "$rc" "$server_errors" > "$evidence/failure.json"; fi
        echo "FAIL phase=$phase rc=$rc server_errors=$server_errors"
    fi
    for container in "$name-prep" "$name-app"; do
        owner=$(docker inspect --format '{{ index .Config.Labels "moontrail.q1.fixture" }}' "$container" 2>/dev/null || true)
        if [ "$owner" = "$nonce" ]; then docker rm -f "$container" >/dev/null 2>&1 || true; fi
    done
    owner=$(docker network inspect --format '{{ index .Labels "moontrail.q1.fixture" }}' "$network" 2>/dev/null || true)
    if [ "$owner" = "$nonce" ]; then docker network rm "$network" >/dev/null 2>&1 || true; fi
    rm -rf -- "$work"
}
trap cleanup EXIT HUP INT TERM
mkdir -m 700 "$evidence"
run() {
    container=$1; net=$2; shift 2
    if [ "$net" = bridge ] && [ -n "$cache" ]; then set -- -v "$cache:/shared-cache:rw" "$@"; fi
    docker run --name "$container" --label "moontrail.q1.fixture=$nonce" --network "$net" --read-only --tmpfs /tmp:rw,nosuid,nodev,size=128m --cap-drop ALL --security-opt no-new-privileges -u "$(id -u):$(id -g)" -v "$dist:/dist:ro" -v "$fixtures:/fixtures:ro" -v "$work:/work:rw" -v "$lane:/lane.json:ro" "$@"
}
run "$name-prep" bridge --rm --entrypoint sh "$image" /fixtures/prepare-dist-consumer.sh "$skeleton"
[ -f "$work/prep.passed" ]
phase=application-setup
docker network create --internal --label "moontrail.q1.fixture=$nonce" "$network" >/dev/null
run "$name-app" "$network" -d --entrypoint sh "$image" -c 'while [ ! -f /work/stop ]; do sleep 1; done' >/dev/null
ip=$(docker inspect --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$name-app")
origin="http://$ip:8123"
docker exec "$name-app" sh /fixtures/browser/setup.sh "$origin"
[ -f "$work/setup.passed" ]
adapter=$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["adapter"])' "$lane")
phase=asset-build
if [ "$adapter" = livewire ]; then
    cat > "$work/input.css" <<EOF
@import "$tools/node_modules/tailwindcss/index.css";
@source "$work/app/vendor/tikhomirov/moontrail/resources/views";
@source "$work/app/resources/views";
EOF
    "$tools/node_modules/.bin/tailwindcss" -i "$work/input.css" -o "$work/app/public/q1c.css" --minify
fi
start() {
    docker exec -d "$name-app" sh -c 'cd /work/app/public; echo $$ >/work/server.pid; exec php -S 0.0.0.0:8123 -t . /work/app/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php >/work/server.log 2>&1'
    for i in $(seq 1 50); do
        if curl --noproxy '*' -fsS --max-time 2 "$origin/q1c/login" >/dev/null 2>&1; then return; fi
        sleep 0.1
    done
    echo 'Synthetic server did not start' >&2; exit 1
}
phase=server-start
start
mkdir "$work/browser-home" "$work/browser-tmp"
browser() {
    env -i PATH="$PATH" HOME="$work/browser-home" TMPDIR="$work/browser-tmp" LANG=C.UTF-8 MOONTRAIL_CHROME="$chrome" node "$fixtures/browser/probe.cjs" "$tools" "$origin" "$adapter" "$1" "$evidence"
}
phase=browser-active
browser active
phase=cache-restart
docker exec "$name-app" sh -c 'kill "$(cat /work/server.pid)"; cd /work/app; php artisan view:cache --no-interaction; php artisan route:cache --no-interaction; php artisan config:cache --no-interaction; php artisan migrate --force --no-interaction >/work/repeat-migrate.log; grep -F "Nothing to migrate" /work/repeat-migrate.log'
start
phase=browser-cached
browser cached
phase=final-evidence
docker exec "$name-app" php /fixtures/verify-dist.php
docker exec "$name-app" php -r 'require "/work/app/vendor/autoload.php"; $data=["php"=>PHP_VERSION,"framework"=>\Composer\InstalledVersions::getPrettyVersion("laravel/framework"),"sqlite"=>(new PDO("sqlite::memory:"))->query("select sqlite_version()")->fetchColumn(),"lock_sha256"=>hash_file("sha256","/work/app/composer.lock")];foreach(["moonshine/moonshine","livewire/livewire","spatie/laravel-activitylog"] as $p) $data[$p]=\Composer\InstalledVersions::isInstalled($p)?\Composer\InstalledVersions::getPrettyVersion($p):null; echo json_encode($data,JSON_THROW_ON_ERROR);' > "$evidence/runtime-versions.json"
"$chrome" --version > "$evidence/chrome-version.txt"
node --version > "$evidence/node-version.txt"
cp "$work/app/composer.lock" "$evidence/consumer.lock"
cp "$work/skeleton-metadata.json" "$work/audit.json" "$dist/manifest.json" "$lane" "$tools/package-lock.json" "$evidence/"
printf '%s\n' "$image" > "$evidence/image-id.txt"
printf PASS > "$evidence/status.txt"
echo "PASS browser lane $adapter exact installed dist"
