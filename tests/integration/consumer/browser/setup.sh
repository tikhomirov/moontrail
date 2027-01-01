#!/bin/sh
set -eu
cd /work/app
php /fixtures/verify-dist.php
php -r 'file_put_contents(".env","APP_NAME=MoonTrailFixture\nAPP_ENV=testing\nAPP_KEY=base64:".base64_encode(random_bytes(32))."\nAPP_DEBUG=false\nAPP_URL=".$argv[1]."\nDB_CONNECTION=sqlite\nDB_DATABASE=/work/app/database/consumer.sqlite\nCACHE_STORE=array\nSESSION_DRIVER=file\nQUEUE_CONNECTION=sync\nLOG_CHANNEL=stderr\n");chmod(".env",0600);' "$1"
touch database/consumer.sqlite
cp /fixtures/ConsumerSubject.php app/Models/ConsumerSubject.php
cp /fixtures/browser/FixtureProvider.php app/Providers/AppServiceProvider.php
cp /fixtures/create-consumer-subjects.php database/migrations/2026_12_31_999999_create_consumer_subjects.php
cp /fixtures/browser/routes.php routes/web.php
cp /fixtures/browser/FixtureController.php app/Http/Controllers/FixtureController.php
cp /fixtures/browser/login.blade.php resources/views/q1c-login.blade.php
cp /fixtures/browser/ui.blade.php resources/views/q1c-ui.blade.php
cp /fixtures/browser/timeline.blade.php resources/views/q1c-timeline.blade.php
adapter=$(php -r '$lane=json_decode(file_get_contents("/lane.json"),true); echo $lane["adapter"];')
spatie=$(php -r '$lane=json_decode(file_get_contents("/lane.json"),true); echo $lane["spatie_version"]!==null?"1":"0";')
php -r '$config=["ui_adapter"=>$argv[1],"activity_logger"=>$argv[2]==="1"?"spatie":"database","authorization"=>["isolated_connection"=>"sqlite","subject_classes"=>[\App\Models\ConsumerSubject::class]],"rollback"=>["validate"=>true,"require_rules"=>true]];file_put_contents("config/moontrail.php","<?php return ".var_export($config,true).";\n");' "$adapter" "$spatie"
if [ "$adapter" = moonshine ]; then
    php -r 'file_put_contents("config/moonshine.php", "<?php return array_replace(require base_path(\"vendor/moonshine/moonshine/src/Laravel/config/moonshine.php\"), [\"use_notifications\"=>false,\"use_database_notifications\"=>false,\"use_profile\"=>false]);");'
fi
php artisan package:discover --no-interaction
if [ "$spatie" = 1 ]; then
    php artisan vendor:publish --provider='Spatie\Activitylog\ActivitylogServiceProvider' --tag=activitylog-migrations --no-interaction
fi
php artisan migrate --force --no-interaction
if [ "$spatie" = 1 ]; then php artisan moontrail:prepare-activity --logger=spatie --database=sqlite --force --no-interaction; fi
if [ "$adapter" = moonshine ]; then
    php artisan vendor:publish --tag=moonshine-assets --no-interaction
    php artisan vendor:publish --tag=moontrail-assets --no-interaction
fi
php /fixtures/browser/fixture.php
[ -f /work/seed.json ]
printf PASS > /work/setup.passed
