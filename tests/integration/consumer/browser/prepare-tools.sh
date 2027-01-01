#!/bin/sh
# Install only pinned public test dependencies into a new disposable directory.
set -eu
here=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
target=${1:?Fresh browser tools directory}
[ ! -e "$target" ]
mkdir -m 700 "$target"
cp "$here/package.json" "$here/package-lock.json" "$target/"
cd "$target"
mkdir -m 700 home cache
env -i PATH="$PATH" HOME="$PWD/home" npm_config_userconfig=/dev/null npm_config_cache="$PWD/cache" npm_config_registry=https://registry.npmjs.org npm ci --ignore-scripts --no-audit --no-fund
cmp "$here/package-lock.json" package-lock.json
node -e 'console.log("Playwright",require("playwright-core/package.json").version)'
node --version
"${MOONTRAIL_CHROME:-/usr/bin/google-chrome}" --version
