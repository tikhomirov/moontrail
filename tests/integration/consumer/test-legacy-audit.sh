#!/bin/sh
# Synthetic controls, run in a disposable PHP runtime, no real advisories modified.
set -eu
fixtures=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT HUP INT TERM
printf '%s\n' '{"advisories":{"laravel/framework":[{"id":"synthetic"}]},"abandoned":[]}' > "$work/legacy.json"
php "$fixtures/verify-legacy-audit.php" "$work/legacy.json" 1
for data in '{"advisories":{"laravel/framework":[{}],"unrelated/package":[{}]},"abandoned":[]}' '{"advisories":{"laravel/framework":[{}]},"abandoned":{"unrelated/package":null}}' '{"advisories":[],"abandoned":[]}' '{}'; do
    printf '%s\n' "$data" > "$work/reject.json"
    if php "$fixtures/verify-legacy-audit.php" "$work/reject.json" 1 > /dev/null 2>&1; then echo 'ERROR: invalid legacy advisory report accepted' >&2; exit 1; fi
done
echo 'PASS legacy audit controls: unrelated advisory, abandoned dependency, mismatch and malformed report rejected'
