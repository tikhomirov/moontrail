#!/bin/sh
set -eu
driver=${1:?driver}
backend=${2:?backend}
cd /work/app
php artisan migrate --force --no-interaction
php artisan moontrail:prepare-activity --logger="$backend" --database="$driver" --force --no-interaction
php /fixtures/upgrade/fixture.php upgraded "$driver" "$backend"
[ -f /work/upgrade.json ]
php artisan config:cache --no-interaction
php artisan route:cache --no-interaction
php artisan view:cache --no-interaction
php artisan migrate --force --no-interaction > /work/repeat-migrate.log
grep -F 'Nothing to migrate' /work/repeat-migrate.log
php /fixtures/upgrade/fixture.php new-first "$driver" "$backend"
[ -f /work/first-new.json ]
