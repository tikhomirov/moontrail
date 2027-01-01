#!/bin/sh
# Networked dependency preparation only; no application code executes here.
set -eu
skeleton=${1:?Exact official Laravel skeleton stable tag required}
case "$skeleton" in v11.*|v12.*|v13.*) ;; *) echo 'Expected exact stable Laravel skeleton tag' >&2; exit 2 ;; esac
mkdir /work/home /work/composer-home /work/cache
cache=/work/cache
[ ! -d /shared-cache ] || cache=/shared-cache
legacy=0
negative=''
security=''
if [ -f /lane.json ]; then
    php -r '$lane=json_decode(file_get_contents("/lane.json"),true,flags:JSON_THROW_ON_ERROR); if ($lane["php"]!==PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION) exit(1); echo "Physical PHP ",PHP_VERSION," lane ",$lane["id"],"\n";'
    legacy=$(php -r '$lane=json_decode(file_get_contents("/lane.json"),true); echo str_starts_with($lane["framework"],"11.")?"1":"0";')
    negative=$(php -r '$lane=json_decode(file_get_contents("/lane.json"),true); echo $lane["expect_incompatible"]??"";')
    security=$(php -r '$lane=json_decode(file_get_contents("/lane.json"),true); echo $lane["expect_security_block"]??"";')
fi
run_composer() {
    env -i PATH="$PATH" HOME=/work/home COMPOSER_HOME=/work/composer-home COMPOSER_CACHE_DIR="$cache" composer "$@"
}
cd /work
run_composer show laravel/laravel "$skeleton" --all --no-interaction --format=json > skeleton-metadata.json
php -r '$v=json_decode(file_get_contents("skeleton-metadata.json"),true,flags:JSON_THROW_ON_ERROR); if ($v["name"]!=="laravel/laravel" || $v["versions"]!==[$argv[1]] || $v["dist"]["type"]!=="zip" || !str_starts_with($v["dist"]["url"],"https://api.github.com/repos/laravel/laravel/zipball/")) exit(1); echo "Official skeleton ",$argv[1]," dist reference ",$v["dist"]["reference"],"\n";' "$skeleton"
run_composer create-project laravel/laravel app "$skeleton" --no-install --no-scripts --no-plugins --prefer-dist --no-interaction --no-progress > skeleton-install.log 2>&1 || { cat skeleton-install.log; exit 1; }
cat skeleton-install.log
grep -F "Installing laravel/laravel ($skeleton): Extracting archive" skeleton-install.log
[ ! -e app/.git ]
php /fixtures/prepare-dist.php
cd /work/app
if [ -f /replay.lock ]; then
    cp /replay.lock composer.lock
    # Replay the exact archived consumer lock, never solve a replacement.
    run_composer validate --no-check-publish --no-interaction --no-plugins
else
    set -- --no-dev --no-install --no-plugins --no-scripts --prefer-dist --no-interaction --no-progress
    if [ "$legacy" = 1 ]; then
        echo 'Laravel 11 EOL compatibility only: advisory blocking disabled solely for this explicit solver lane; unrelated advisory audit remains mandatory.'
        set -- "$@" --no-blocking
    fi
    rc=0
    run_composer update "$@" > /work/solver.log 2>&1 || rc=$?
    cat /work/solver.log
    if [ "$rc" -ne 0 ]; then
        if [ -n "$security" ] && grep -F "$security" /work/solver.log >/dev/null && grep -F 'moonshine/moonshine 4.8.0' /work/solver.log | grep -F 'affected by security advisories' >/dev/null; then
            printf 'SECURITY-BLOCKED\n' > /work/security-blocked.passed
            exit 0
        fi
        case "$negative" in
            php13) grep -Eq "laravel/framework.*requires? php \^8\.3.*does not satisfy" /work/solver.log || exit "$rc" ;;
            *) exit "$rc" ;;
        esac
        printf 'UPSTREAM-INCOMPATIBLE\n' > /work/incompatible.passed
        exit 0
    fi
    [ -z "$negative" ] || { echo 'Expected incompatibility but Composer solved it' >&2; exit 1; }
    if [ -n "$security" ] && [ "$legacy" != 1 ]; then echo 'Expected advisory-blocked solver succeeded' >&2; exit 1; fi
fi
if [ "$legacy" = 1 ]; then
    audit_rc=0
    run_composer audit --locked --no-dev --no-plugins --format=json > /work/audit.json || audit_rc=$?
    [ "$audit_rc" -eq 0 ] || [ "$audit_rc" -eq 1 ] || exit "$audit_rc"
    if [ -n "$security" ]; then
        # Explicit historical lane may solve under Laravel 11's approved EOL
        # exception; never execute the application when an unrelated advisory exists.
        if php /fixtures/verify-legacy-audit.php /work/audit.json "$audit_rc"; then
            echo 'Expected legacy audit to reject unrelated advisory' >&2; exit 1
        fi
        [ "$audit_rc" -eq 1 ]
        php -r '$r=json_decode(file_get_contents("/work/audit.json"),true,flags:JSON_THROW_ON_ERROR); if(!in_array($argv[1],array_column($r["advisories"]["moonshine/moonshine"]??[],"advisoryId"),true)) exit(1); echo "Verified unrelated MoonShine advisory ",$argv[1],"; no runtime installation accepted\n";' "$security"
        printf 'SECURITY-BLOCKED\n' > /work/security-blocked.passed
        exit 0
    fi
    php /fixtures/verify-legacy-audit.php /work/audit.json "$audit_rc"
else
    run_composer audit --locked --no-dev --no-plugins --format=json > /work/audit.json
    echo 'PASS modern dependency audit (no reported advisories/abandoned packages)'
fi
run_composer install --no-dev --no-plugins --no-scripts --prefer-dist --no-interaction --no-progress
if [ -f /replay.lock ]; then cmp /replay.lock composer.lock; echo "PASS exact consumer lock replay unchanged"; fi
run_composer check-platform-reqs --no-dev --no-plugins
printf 'PASS dependency preparation %s; PHP %s; lock SHA256 ' "$skeleton" "$(php -r 'echo PHP_VERSION;')"
sha256sum composer.lock | cut -d' ' -f1
printf PASS > /work/prep.passed
