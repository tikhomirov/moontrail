#!/bin/sh
set -eu
driver=${1:?driver}
backend=${2:?backend}
mode=${3:-interrupted}
cd /work/app
php /fixtures/upgrade/verify-old-install.php
cmp composer.lock /work/old.lock
# Solver was independently audited beforehand; the same actual consumer is
# updated only after backup, with network disabled and no plugin/script execution.
run_composer() {
    env -i PATH="$PATH" HOME=/work/home COMPOSER_HOME=/work/composer-home COMPOSER_CACHE_DIR=/work/cache COMPOSER_DISABLE_NETWORK=1 composer "$@"
}
php /fixtures/upgrade/prepare-package.php upgrade /work/app
run_composer update tikhomirov/moontrail --with-dependencies --no-dev --no-install --no-plugins --no-scripts --prefer-dist --no-interaction --no-progress
cmp composer.lock /work/plan/composer.lock
php /fixtures/upgrade/prepare-package.php compare-locks /work/old.lock composer.lock
run_composer install --no-dev --no-plugins --no-scripts --prefer-dist --no-interaction --no-progress
php /fixtures/verify-dist.php
php artisan package:discover --no-interaction
if [ "$mode" = normal ]; then
    # Genuine ordinary documented upgrade, no per-migration selection.
    php artisan migrate --force --no-interaction
    php artisan moontrail:prepare-activity --logger="$backend" --database="$driver" --force --no-interaction
    php /fixtures/upgrade/fixture.php normal-upgraded "$driver" "$backend"
    php artisan config:cache --no-interaction
    php artisan route:cache --no-interaction
    php artisan view:cache --no-interaction
    php artisan migrate --force --no-interaction > /work/repeat-migrate.log
    grep -F 'Nothing to migrate' /work/repeat-migrate.log
    php /fixtures/upgrade/fixture.php new-first "$driver" "$backend"
    [ -f /work/normal-upgrade.json ] && [ -f /work/first-new.json ]
    exit
fi
php artisan migrate --path=vendor/tikhomirov/moontrail/database/migrations/2026_12_31_000005_create_version_ledger.php --force --no-interaction
php artisan migrate --path=vendor/tikhomirov/moontrail/database/migrations/2026_12_31_000006_create_rollback_consumptions.php --force --no-interaction
php /fixtures/upgrade/fixture.php interrupt "$driver" "$backend"
[ -f /work/interrupt.json ]
