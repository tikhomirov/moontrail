#!/bin/sh
set -eu
root=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
vendor="${MOONTRAIL_VENDOR:-$root/vendor}"
driver="${1:-sqlite}"
network=none
if [ "$driver" != sqlite ]; then
 network="${2:?provide dedicated internal network}"
fi
# Explicit isolated test image, e.g. a pinned PHP/PDO-only fixture image.
image=${MOONTRAIL_PROBE_IMAGE:?Set MOONTRAIL_PROBE_IMAGE to a pinned isolated PHP/PDO test image}
owner=${MOONTRAIL_SOURCE_RUN_ID:-moontrail-source-$$}
app="moontrail-ledger-source-${driver}-$$"
cleanup() {
    current=$(docker inspect --format '{{ index .Config.Labels "moontrail.source.fixture" }}' "$app" 2>/dev/null || true)
    if [ "$current" = "$owner" ]; then docker rm -f "$app" >/dev/null 2>&1 || true; fi
}
trap cleanup EXIT INT TERM
docker run --rm --name "$app" --label "moontrail.source.fixture=$owner" --network "$network" --read-only --tmpfs /tmp:rw,nosuid,nodev,size=256m --tmpfs /work:rw,nosuid,nodev,size=650m,mode=1777 --cap-drop ALL --security-opt no-new-privileges -u "$(id -u):$(id -g)" -e PROBE_DRIVER="$driver" -v "$root:/source:ro" -v "$vendor:/vendor-source:ro" --entrypoint sh "$image" -c 'set -e; cp -a /source/src /source/tests /source/database /source/composer.json /work/; cp -a /vendor-source /work/vendor; cd /work; sh tests/integration/exercise-version-ledger.sh'
