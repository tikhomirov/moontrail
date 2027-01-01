#!/bin/sh
# Docker runner: dependency downloads in one disposable container, actual app
# execution in a second offline container. No host Composer config or app mount.
set -eu
fixtures=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
dist=$(CDPATH='' cd -- "${1:?Validated dist directory}" && pwd)
image=${2:?Existing PHP test image tag or digest}
skeleton=${3:?Exact official stable Laravel skeleton tag}
evidence=${4:-}
replay=${5:-}
lane=${6:-}
cache=${7:-}
if [ -n "$lane" ]; then
    case "$lane" in /*) ;; *) echo 'Lane definition must be absolute' >&2; exit 2 ;; esac
    [ -f "$lane" ] && [ ! -L "$lane" ]
fi
if [ -n "$cache" ]; then
    case "$cache" in /*) ;; *) echo 'Synthetic shared cache must be absolute' >&2; exit 2 ;; esac
    [ -d "$cache" ] && [ ! -L "$cache" ]
fi
if [ -n "$replay" ]; then
    case "$replay" in /*) ;; *) echo "Replay lock must be an absolute exact evidence file" >&2; exit 2 ;; esac
    [ -f "$replay" ] && [ ! -L "$replay" ]
fi
if [ -n "$evidence" ]; then
    case "$evidence" in /*) ;; *) echo "Evidence directory must be an absolute fresh path" >&2; exit 2 ;; esac
    [ ! -e "$evidence" ]
fi
[ -f "$dist/manifest.json" ]
image_id=$(docker image inspect --format '{{.Id}}' "$image")
work=$(mktemp -d)
nonce=$(basename "$work")
container_prefix="moontrail-q1-$nonce"
phase=dependency-preparation
cleanup() {
    rc=$?
    if [ "$rc" -ne 0 ] && [ -n "$evidence" ]; then
        mkdir -p -m 700 "$evidence"
        if [ ! -f "$evidence/failure.json" ]; then printf '{"phase":"%s","exit":%s}\n' "$phase" "$rc" > "$evidence/failure.json"; fi
        echo "FAIL phase=$phase rc=$rc"
    fi
    for network in bridge none; do
        name="$container_prefix-$network"
        owner=$(docker inspect --format '{{ index .Config.Labels "moontrail.q1.fixture" }}' "$name" 2>/dev/null || true)
        if [ "$owner" = "$nonce" ]; then docker rm -f "$name" >/dev/null 2>&1 || true; fi
    done
    rm -rf -- "$work"
}
trap cleanup EXIT HUP INT TERM
printf 'Exact local PHP test image %s; skeleton %s\n' "$image_id" "$skeleton"
run() {
    network=$1
    shift
    if [ -n "$replay" ]; then
        set -- -v "$replay:/replay.lock:ro" --entrypoint sh "$image_id" "$@"
    else
        set -- --entrypoint sh "$image_id" "$@"
    fi
    if [ -n "$lane" ]; then set -- -v "$lane:/lane.json:ro" "$@"; fi
    if [ -n "$cache" ] && [ "$network" = bridge ]; then set -- -v "$cache:/shared-cache:rw" "$@"; fi
    docker run --rm --name "$container_prefix-$network" --label "moontrail.q1.fixture=$nonce" --network "$network" --read-only --tmpfs /tmp:rw,nosuid,nodev,size=128m --cap-drop ALL --security-opt no-new-privileges -u "$(id -u):$(id -g)" -v "$dist:/dist:ro" -v "$fixtures:/fixtures:ro" -v "$work:/work:rw" "$@"
}
run bridge /fixtures/prepare-dist-consumer.sh "$skeleton"
if [ -f "$work/incompatible.passed" ] || [ -f "$work/security-blocked.passed" ]; then
    [ -n "$evidence" ] || exit 1
    mkdir -m 700 -- "$evidence"
    cp "$work/solver.log" "$evidence/solver.log"
    cp "$work/skeleton-metadata.json" "$evidence/skeleton-metadata.json"
    cp "$dist/manifest.json" "$evidence/dist-manifest.json"
    cp "$lane" "$evidence/lane.json"
    printf '%s\n' "$image_id" > "$evidence/image-id.txt"
    if [ -f "$work/security-blocked.passed" ]; then
        cp "$work/security-blocked.passed" "$evidence/status.txt"
        if [ -f "$work/audit.json" ]; then cp "$work/audit.json" "$evidence/audit.json"; fi
        echo 'SECURITY-BLOCKED: exact upstream advisory verified; no runtime claimed'
    else
        cp "$work/incompatible.passed" "$evidence/status.txt"
        echo 'UPSTREAM-INCOMPATIBLE: exact solver diagnostic verified; no runtime claimed'
    fi
    exit 0
fi
[ -f "$work/prep.passed" ]
phase=actual-installed-runtime
run none /fixtures/exercise-dist-consumer.sh
[ -f "$work/consumer.passed" ]
phase=final-evidence
# Retain only public immutable dependency metadata and synthetic pass evidence.
# Never copy .env, cached config, database, app logs, home or credentials.
if [ -n "$evidence" ]; then
    mkdir -m 700 -- "$evidence"
    cp "$work/app/composer.lock" "$evidence/consumer.lock"
    cp "$work/skeleton-metadata.json" "$evidence/skeleton-metadata.json"
    cp "$dist/manifest.json" "$evidence/dist-manifest.json"
    cp "$work/http-uncached.json" "$work/http-cached.json" "$evidence/"
    printf '%s\n' "$image_id" > "$evidence/image-id.txt"
    cp "$work/runtime-versions.json" "$evidence/runtime-versions.json"
    cp "$work/audit.json" "$evidence/audit.json"
    if [ -n "$lane" ]; then cp "$lane" "$evidence/lane.json"; fi
    for phase in native none; do
        if [ -f "$work/http-$phase.json" ]; then cp "$work/http-$phase.json" "$evidence/"; fi
    done
    printf 'PASS\n' > "$evidence/status.txt"
fi
