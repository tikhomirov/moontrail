#!/bin/sh
set -eu
driver=${1:?driver}; backend=${2:?backend}; redis_mode=${3:?redis}
cd /work/app
php /fixtures/verify-dist.php
php -r '$db=$argv[1]==="sqlite"?"DB_CONNECTION=sqlite\nDB_DATABASE=/work/app/database/roundtrip.sqlite\n":"DB_CONNECTION=".$argv[1]."\nDB_HOST=probe-db\nDB_PORT=".($argv[1]==="mysql"?3306:5432)."\nDB_DATABASE=probe\nDB_USERNAME=probe\nDB_PASSWORD=synthetic-probe-password\n"; $cache=$argv[2]==="yes"?"CACHE_STORE=redis\nREDIS_CLIENT=phpredis\nREDIS_HOST=probe-redis\nREDIS_PORT=6379\n":"CACHE_STORE=array\n";file_put_contents(".env","APP_NAME=MoonTrailRoundtrip\nAPP_ENV=testing\nAPP_KEY=base64:".base64_encode(random_bytes(32))."\nAPP_DEBUG=false\n".$db.$cache."SESSION_DRIVER=array\nQUEUE_CONNECTION=sync\nLOG_CHANNEL=stderr\n");chmod(".env",0600);' "$driver" "$redis_mode"
[ "$driver" != sqlite ] || touch database/roundtrip.sqlite
cp /fixtures/upgrade/UpgradeSubject.php /fixtures/upgrade/UpgradeUnattested.php app/Models/
cp /fixtures/upgrade/FixtureProvider.php app/Providers/AppServiceProvider.php
cp /fixtures/upgrade/create-subjects.php database/migrations/2026_12_31_999999_create_roundtrip_subjects.php
php artisan package:discover --no-interaction
php artisan moontrail:install --ui=headless --logger="$backend" --no-interaction
php -r 'require "vendor/autoload.php"; $c=require "config/moontrail.php"; $c["authorization"]=["isolated_connection"=>$argv[1],"subject_classes"=>[\App\Models\UpgradeSubject::class]]; $c["activity_logger"]=$argv[2]; file_put_contents("config/moontrail.php","<?php return ".var_export($c,true).";\n");' "$driver" "$backend"
if [ "$backend" = spatie ]; then php artisan vendor:publish --provider='Spatie\Activitylog\ActivitylogServiceProvider' --tag=activitylog-migrations --no-interaction; fi
php artisan migrate --force --no-interaction
php artisan moontrail:prepare-activity --logger="$backend" --database="$driver" --force --no-interaction
php /fixtures/roundtrip/roundtrip.php seed "$driver" "$backend"
[ -f /work/fresh-roundtrip.json ]
php /fixtures/roundtrip/roundtrip.php atomic-failure "$driver" "$backend"
[ -f /work/atomic-failure.json ]
php /fixtures/roundtrip/roundtrip.php invalid-prune "$driver" "$backend"
[ -f /work/invalid-prune.json ]
php artisan moontrail:prune --activity-only --days=90 --no-interaction
php artisan moontrail:prune --versions-only --days=90 --no-interaction
php artisan config:cache --no-interaction
php artisan route:cache --no-interaction
php artisan view:cache --no-interaction
php artisan migrate --force --no-interaction > /work/repeat-migrate.log
grep -F 'Nothing to migrate' /work/repeat-migrate.log
php /fixtures/roundtrip/roundtrip.php after-prune "$driver" "$backend"
[ -f /work/retention-restart.json ]
if [ "$redis_mode" = yes ]; then
    php /fixtures/roundtrip/roundtrip.php redis-app "$driver" "$backend"
    [ -f /work/redis-app.json ]; rm /work/redis-app.json
    php /fixtures/roundtrip/roundtrip.php redis-app "$driver" "$backend"
    [ -f /work/redis-app.json ]
fi
php /fixtures/roundtrip/custom-prune.php "$driver" "$backend"
[ -f /work/custom-prune.json ]
php /fixtures/verify-dist.php
printf PASS > /work/roundtrip.passed
