#!/bin/sh
set -eu
driver=${1:?driver}
backend=${2:?backend}
cd /work/app
php /fixtures/upgrade/verify-old-install.php
php -r '$db=$argv[1]==="sqlite"?"DB_CONNECTION=sqlite\nDB_DATABASE=/work/app/database/upgrade.sqlite\n":"DB_CONNECTION=".$argv[1]."\nDB_HOST=probe-db\nDB_PORT=".($argv[1]==="mysql"?3306:5432)."\nDB_DATABASE=probe\nDB_USERNAME=probe\nDB_PASSWORD=synthetic-probe-password\n";file_put_contents(".env","APP_NAME=MoonTrailUpgrade\nAPP_ENV=testing\nAPP_KEY=base64:".base64_encode(random_bytes(32))."\nAPP_DEBUG=false\n".$db."CACHE_STORE=array\nSESSION_DRIVER=array\nQUEUE_CONNECTION=sync\nLOG_CHANNEL=stderr\n");chmod(".env",0600);' "$driver"
[ "$driver" != sqlite ] || touch database/upgrade.sqlite
cp /fixtures/upgrade/UpgradeSubject.php /fixtures/upgrade/UpgradeUnattested.php app/Models/
cp /fixtures/upgrade/FixtureProvider.php app/Providers/AppServiceProvider.php
cp /fixtures/upgrade/create-subjects.php database/migrations/2026_12_31_999999_create_upgrade_subjects.php
php artisan package:discover --no-interaction
php artisan moontrail:install --ui=headless --logger="$backend" --no-interaction
php /fixtures/upgrade/configure-old.php "$driver" "$backend"
if [ "$backend" = spatie ]; then
    php artisan vendor:publish --provider='Spatie\Activitylog\ActivitylogServiceProvider' --tag=activitylog-migrations --no-interaction
fi
php artisan migrate --force --no-interaction
php /fixtures/upgrade/fixture.php old-seed "$driver" "$backend"
[ -f /work/old-seed.passed ]
php artisan moontrail:prune --activity-only --days=90 --no-interaction
php /fixtures/upgrade/fixture.php old-check "$driver" "$backend"
[ -f /work/old-check.passed ]
