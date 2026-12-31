#!/bin/sh
# Usage: sh tests/integration/run-runtime-consumer-probe.sh <PHP platform> [Laravel constraint|auto] [Brick constraint|auto]
set -eu
root=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
platform=${1:?Specify the Composer PHP platform version}
laravel=${2:-auto}
brick=${3:-auto}
case "$platform" in 8.2.*|8.3.*|8.4.*|8.5.*) ;; *) echo 'Unsupported probe platform' >&2; exit 2 ;; esac
case "$laravel" in auto|11.\*|12.\*|13.\*) ;; *) echo 'Unsupported probe Laravel constraint' >&2; exit 2 ;; esac
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT HUP INT TERM
mkdir "$work/package" "$work/consumer" "$work/composer-home"
# Ignore inherited Composer configuration and credentials; only an explicitly
# designated disposable probe cache can be shared across test matrix cases.
probe_cache=${MOONTRAIL_PROBE_CACHE_DIR:-$work/composer-cache}
run_composer() {
    env -i PATH="$PATH" HOME="$work" COMPOSER_HOME="$work/composer-home" COMPOSER_CACHE_DIR="$probe_cache" composer "$@"
}
cp -a "$root/composer.json" "$root/src" "$root/config" "$root/database" "$root/lang" "$root/resources" "$root/routes" "$work/package/"
cp "$root/tests/integration/runtime-consumer-probe.php" "$work/consumer/probe.php"
cd "$work/consumer"
# Do not run any dependency scripts or plugins, or access an existing host app.
php -r '
    $requires = ["tikhomirov/moontrail" => "1.4.0"];
    if ($argv[2] !== "auto") $requires["laravel/framework"] = $argv[2];
    if ($argv[3] !== "auto") $requires["brick/math"] = $argv[3];
    $definition = ["name" => "moontrail/runtime-consumer-probe", "require" => $requires,
        "repositories" => [["type" => "path", "url" => "../package", "options" => ["symlink" => false, "versions" => ["tikhomirov/moontrail" => "1.4.0"]]]],
        "autoload" => ["psr-4" => ["App\\" => "app/"]],
        "config" => ["platform" => ["php" => $argv[1]], "allow-plugins" => false], "minimum-stability" => "stable"];
    file_put_contents("composer.json", json_encode($definition, JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
' "$platform" "$laravel" "$brick"
printf 'Runtime-only probe: Composer PHP platform %s; Laravel %s; Brick %s\n' "$platform" "$laravel" "$brick"
set -- --no-install --no-dev --no-plugins --no-scripts --prefer-dist --no-interaction --no-progress
if [ "$laravel" = '11.*' ]; then
    # Laravel 11 is EOL: this explicit legacy compatibility check alone permits
    # its existing security advisories. This is not a production recommendation.
    echo 'LEGACY COMPATIBILITY ONLY: Laravel 11 is EOL; Composer advisory blocking disabled for this solver invocation.'
    set -- "$@" --no-blocking
fi
run_composer update "$@"
if [ "$laravel" = '11.*' ]; then
    audit_rc=0
    run_composer audit --locked --no-dev --no-plugins --format=json > "$work/audit.json" || audit_rc=$?
    env -i PATH="$PATH" HOME="$work" php "$root/tests/integration/consumer/verify-legacy-audit.php" "$work/audit.json" "$audit_rc"
else
    run_composer audit --locked --no-dev --no-plugins
fi
run_composer install --no-dev --no-plugins --no-scripts --prefer-dist --no-interaction --no-progress
run_composer check-platform-reqs --no-dev --no-plugins
env -i PATH="$PATH" HOME="$work" php probe.php
# Laravel can render an uncaught bootstrap error without a nonzero process exit.
# Require the terminal success marker from the complete fixture, never exit alone.
test -f probe.passed
