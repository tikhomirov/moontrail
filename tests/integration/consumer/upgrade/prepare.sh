#!/bin/sh
set -eu
framework=${1:?framework}
skeleton=${2:?skeleton}
backend=${3:?backend}
mkdir /work/home /work/composer-home /work/cache
run_composer() {
    env -i PATH="$PATH" HOME=/work/home COMPOSER_HOME=/work/composer-home COMPOSER_CACHE_DIR=/work/cache composer "$@"
}
cd /work
run_composer show laravel/laravel "$skeleton" --all --no-interaction --format=json > skeleton-metadata.json
php -r '$v=json_decode(file_get_contents("skeleton-metadata.json"),true,flags:JSON_THROW_ON_ERROR); if($v["versions"]!==[$argv[1]]||$v["dist"]["type"]!=="zip"||!str_starts_with($v["dist"]["url"],"https://api.github.com/repos/laravel/laravel/zipball/"))exit(1);' "$skeleton"
run_composer create-project laravel/laravel app "$skeleton" --no-install --no-scripts --no-plugins --prefer-dist --no-interaction --no-progress
[ ! -e app/.git ]
php /fixtures/upgrade/prepare-package.php configure "$framework" "$backend"
cd /work/app
run_composer update --no-dev --no-install --no-plugins --no-scripts --prefer-dist --no-interaction --no-progress
run_composer audit --locked --no-dev --no-plugins --format=json > /work/old-audit.json
run_composer install --no-dev --no-plugins --no-scripts --prefer-dist --no-interaction --no-progress
run_composer check-platform-reqs --no-dev --no-plugins
php /fixtures/upgrade/verify-old-install.php
cp composer.lock /work/old.lock
mkdir /work/plan
cp composer.json composer.lock /work/plan/
php /fixtures/upgrade/prepare-package.php upgrade /work/plan
cd /work/plan
run_composer update tikhomirov/moontrail --with-dependencies --no-dev --no-install --no-plugins --no-scripts --prefer-dist --no-interaction --no-progress
run_composer audit --locked --no-dev --no-plugins --format=json > /work/new-audit.json
php /fixtures/upgrade/prepare-package.php compare-locks /work/old.lock /work/plan/composer.lock
printf PASS > /work/prepare.passed
