#!/bin/sh
# Offline; only this disposable app/SQLite file and isolated loopback HTTP.
set -eu
[ -f /work/prep.passed ]
cd /work/app
export HOME=/work/home
php /fixtures/verify-dist.php
[ -f /work/dist.passed ]
# Prove the installed file hash gate is not a no-op, without leaving any changed
# package bytes. The disposable copy is restored before any Laravel code runs.
cp vendor/tikhomirov/moontrail/composer.json /work/package-original.json
printf '\n' >> vendor/tikhomirov/moontrail/composer.json
if php /fixtures/verify-dist.php > /work/tamper.log 2>&1; then
    echo 'ERROR: tampered installed package accepted' >&2
    exit 1
fi
grep -F 'Installed file list/hash differs from exact extracted Git manifest.' /work/tamper.log >/dev/null
cp /work/package-original.json vendor/tikhomirov/moontrail/composer.json
rm /work/dist.passed
php /fixtures/verify-dist.php
[ -f /work/dist.passed ]
echo 'PASS actual installed-byte tamper rejected and exact package restored'

# No inherited .env, application data, cached config or real DB credentials.
php -r 'file_put_contents(".env", "APP_NAME=MoonTrailProbe\nAPP_ENV=testing\nAPP_KEY=base64:".base64_encode(random_bytes(32))."\nAPP_DEBUG=false\nAPP_URL=http://127.0.0.1:8123\nDB_CONNECTION=sqlite\nDB_DATABASE=/work/app/database/consumer.sqlite\nCACHE_STORE=array\nSESSION_DRIVER=array\nQUEUE_CONNECTION=sync\nLOG_CHANNEL=stderr\n"); chmod(".env",0600);'
touch database/consumer.sqlite
cp /fixtures/ConsumerSubject.php app/Models/ConsumerSubject.php
cp /fixtures/ConsumerProbeController.php app/Http/Controllers/ConsumerProbeController.php
cp /fixtures/ConsumerAdapterSmoke.php app/Http/Controllers/ConsumerAdapterSmoke.php
cp /fixtures/create-consumer-subjects.php database/migrations/2026_12_31_999999_create_consumer_subjects.php
printf '\n\\Illuminate\\Support\\Facades\\Route::get("/__moontrail_dist_probe", \\App\\Http\\Controllers\\ConsumerProbeController::class)->name("moontrail.dist.fixture");\n' >> routes/web.php
adapter=headless
spatie=0
if [ -f /lane.json ]; then
    adapter=$(php -r '$lane=json_decode(file_get_contents("/lane.json"),true); echo $lane["adapter"];')
    spatie=$(php -r '$lane=json_decode(file_get_contents("/lane.json"),true); echo $lane["spatie_version"]!==null?"1":"0";')
fi
write_config() {
    php -r '$config=["ui_adapter"=>$argv[1],"activity_logger"=>$argv[2],"authorization"=>["isolated_connection"=>"sqlite","subject_classes"=>[]]]; file_put_contents("config/moontrail.php","<?php return ".var_export($config,true).";\n");' "$adapter" "$1"
}
if [ "$spatie" = 1 ]; then driver=spatie; else driver=database; fi
# Actual fresh official application with no published MoonTrail config stays
# headless even when a supported optional MoonShine package is installed.
[ ! -e config/moontrail.php ]
php artisan package:discover --no-interaction
php /fixtures/fixture.php preflight "$driver" headless
[ -f /work/preflight.passed ]
echo 'PASS actual fresh no-published-config defaults to headless'
if [ "$adapter" != moonshine ]; then
    # No MoonShine package in these lanes: explicit unavailable selection must fail
    # with actionable support message, never silently mount an incomplete adapter.
    write_config auto
    php -r '$c=require "config/moontrail.php"; $c["ui_adapter"]="moonshine"; file_put_contents("config/moontrail.php","<?php return ".var_export($c,true).";\n");'
    if php artisan package:discover --no-interaction > /work/unsupported-adapter.log 2>&1; then
        echo 'ERROR: explicit unavailable MoonShine selection succeeded' >&2; exit 1
    fi
    grep -F 'MoonTrail MoonShine UI requires moonshine/moonshine ^4.18.2 or ^5.0' /work/unsupported-adapter.log >/dev/null
    echo 'PASS actual missing optional MoonShine explicit selection rejected'
fi
write_config auto
php artisan package:discover --no-interaction
if [ "$spatie" = 1 ]; then
    php artisan vendor:publish --provider='Spatie\Activitylog\ActivitylogServiceProvider' --tag=activitylog-migrations --no-interaction
fi
rm /work/preflight.passed
php /fixtures/fixture.php preflight "$driver" "$adapter"
[ -f /work/preflight.passed ]
php artisan migrate --force --no-interaction
if [ "$spatie" = 1 ]; then
    php artisan moontrail:prepare-activity --logger=spatie --database=sqlite --force --no-interaction
fi
php /fixtures/fixture.php seed "$driver" "$adapter"
[ -f /work/seed.passed ]

server_pid=''
stop_server() {
    if [ -n "$server_pid" ]; then kill "$server_pid" 2>/dev/null || true; wait "$server_pid" 2>/dev/null || true; server_pid=''; fi
}
trap stop_server EXIT HUP INT TERM
request() {
    phase=$1
    cached=$2
    actual_driver=$3
    cd /work/app/public
    php -S 127.0.0.1:8123 -t . /work/app/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php > "/work/server-$phase.log" 2>&1 &
    server_pid=$!
    status=''
    for _ in $(seq 1 50); do
        kill -0 "$server_pid" 2>/dev/null || { echo 'HTTP server exited'; exit 1; }
        if status=$(curl --noproxy '*' --max-time 10 -sS -o "/work/http-$phase.json" -w '%{http_code}' http://127.0.0.1:8123/__moontrail_dist_probe 2>/dev/null); then break; fi
        sleep 0.1
    done
    [ "$status" = 200 ] || { echo "Unexpected actual HTTP status: $status"; tail -30 "/work/server-$phase.log"; exit 1; }
    php -r '$json=json_decode(file_get_contents("/work/http-".$argv[1].".json"),true,flags:JSON_THROW_ON_ERROR); $headless=$argv[3]==="headless"; $count=$argv[4]==="none"?0:2; $expected=["fixture"=>"moontrail-dist-consumer","headless"=>$headless,"driver"=>$argv[4],"name"=>"second","version"=>2,"activity_count"=>$count,"verified_link"=>$count>0,"protected_omitted"=>true,"config_cached"=>$argv[2]==="cached","routes_cached"=>$argv[2]==="cached","adapter"=>$argv[3],"adapter_smoke"=>!$headless,"scoped_rows"=>$headless?null:$count]; if ($json!==$expected) throw new RuntimeException("Unexpected real HTTP semantic response"); echo "PASS actual HTTP 200 ",$argv[1]," ",json_encode($json),"\n";' "$phase" "$cached" "$adapter" "$actual_driver"
    stop_server
    cd /work/app
}
cache_app() {
    php artisan view:cache --no-interaction
    php artisan route:cache --no-interaction
    php artisan config:cache --no-interaction
    php artisan migrate --force --no-interaction > /work/repeat-migrate.log
    grep -F "Nothing to migrate" /work/repeat-migrate.log
    php artisan route:list --json > /work/routes.json
    php -r '$routes=json_decode(file_get_contents("/work/routes.json"),true,flags:JSON_THROW_ON_ERROR); $found=false; $moonshine=false; foreach ($routes as $r) {if (($r["name"]??null)==="moontrail.dist.fixture") $found=true; if(str_starts_with((string)($r["name"]??""),"moonshine.moontrail.")) $moonshine=true;} if(!$found || $moonshine!==($argv[1]==="moonshine")) exit(1);' "$adapter"
}
request uncached uncached "$driver"
cache_app
request cached cached "$driver"

# Representative stock-Spatie lanes prove actual auto selection and subsequent
# explicit native/none configuration on separate application processes.
if [ "$spatie" = 1 ]; then
    php artisan config:clear --no-interaction
    write_config database
    php /fixtures/fixture.php preflight database "$adapter"
    php artisan migrate --force --no-interaction
    php artisan moontrail:prepare-activity --logger=database --database=sqlite --force --no-interaction
    rm /work/seed.passed
    php /fixtures/fixture.php seed database "$adapter"
    [ -f /work/seed.passed ]
    cache_app
    request native cached database
    php artisan config:clear --no-interaction
    write_config none
    php /fixtures/fixture.php preflight none "$adapter"
    rm /work/seed.passed
    php /fixtures/fixture.php seed none "$adapter"
    [ -f /work/seed.passed ]
    cache_app
    request none cached none
fi
php /fixtures/verify-dist.php
[ -f /work/dist.passed ]
php -r 'require "vendor/autoload.php"; $versions=["php"=>PHP_VERSION,"framework"=>\Composer\InstalledVersions::getPrettyVersion("laravel/framework"),"brick"=>\Composer\InstalledVersions::getPrettyVersion("brick/math"),"sqlite"=>(new PDO("sqlite::memory:"))->query("select sqlite_version()")->fetchColumn(),"lock_sha256"=>hash_file("sha256","composer.lock")]; foreach (["livewire/livewire","moonshine/moonshine","spatie/laravel-activitylog"] as $p) $versions[$p]=\Composer\InstalledVersions::isInstalled($p)?\Composer\InstalledVersions::getPrettyVersion($p):null; file_put_contents("/work/runtime-versions.json",json_encode($versions,JSON_THROW_ON_ERROR)."\n");'
printf 'PASS' > /work/consumer.passed
printf 'PASS exact dist official Laravel consumer, physical PHP %s, adapter %s, backend %s\n' "$(php -r 'echo PHP_VERSION;')" "$adapter" "$driver"
