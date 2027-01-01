#!/bin/sh
# Actual old released distribution -> candidate, complete isolated backup and
# recovery. No host database connections, real app paths or inherited credentials.
set -eu
fixtures=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
old=$(realpath "${1:?old dist}")
dist=$(realpath "${2:?candidate dist}")
driver=${3:?driver}
backend=${4:?backend}
evidence=${5:?fresh evidence directory}
case "$driver" in sqlite|mysql|pgsql) ;; *) exit 2 ;; esac
case "$backend" in database|spatie) ;; *) exit 2 ;; esac
[ ! -e "$evidence" ]; mkdir -m 700 "$evidence"
image=$(docker image inspect --format '{{.Id}}' "${MOONTRAIL_DB_PHP_IMAGE:?Set the pinned test image via the CI runtime build}")
db_image=none
if [ "$driver" = mysql ]; then db_image=$(docker image inspect --format '{{.Id}}' "${MOONTRAIL_MYSQL_IMAGE:-mysql:8.0}"); fi
if [ "$driver" = pgsql ]; then db_image=$(docker image inspect --format '{{.Id}}' "${MOONTRAIL_PGSQL_IMAGE:-postgres:alpine}"); fi
work=$(mktemp -d /tmp/moontrail-q1d-XXXXXX)
nonce=$(basename "$work")
name="$nonce"
primary="$name-primary"
recovery="$name-recovery"
phase=initialization
case "$backend" in
 database) framework=12.78.0; skeleton=v12.12.2; spatie=null ;;
 spatie) framework=13.50.0; skeleton=v13.11.0; spatie='"4.12.3"' ;;
esac
printf '{"id":"q1d-%s-%s","php":"8.3","framework":"%s","skeleton":"%s","adapter":"headless","adapter_version":null,"spatie_version":%s}\n' "$driver" "$backend" "$framework" "$skeleton" "$spatie" > "$work/lane.json"
cp "$work/lane.json" "$evidence/lane.json"
cleanup_db() {
    label=$1
    db="$label-db"; net="$label-net"
    owner=$(docker inspect --format '{{ index .Config.Labels "moontrail.q1d.fixture" }}' "$db" 2>/dev/null || true)
    if [ "$owner" = "$nonce" ]; then docker rm -f "$db" >/dev/null 2>&1 || true; fi
    owner=$(docker network inspect --format '{{ index .Labels "moontrail.q1d.fixture" }}' "$net" 2>/dev/null || true)
    if [ "$owner" = "$nonce" ]; then docker network rm "$net" >/dev/null 2>&1 || true; fi
}
cleanup() {
    rc=$?
    if [ "$rc" -ne 0 ]; then
        if [ ! -f "$evidence/failure.json" ]; then printf '{"phase":"%s","exit":%s}\n' "$phase" "$rc" > "$evidence/failure.json"; fi
        echo "FAIL phase=$phase rc=$rc"
    fi
    owner=$(docker inspect --format '{{ index .Config.Labels "moontrail.q1d.fixture" }}' "$name-app" 2>/dev/null || true)
    if [ "$owner" = "$nonce" ]; then docker rm -f "$name-app" >/dev/null 2>&1 || true; fi
    cleanup_db "$recovery"
    cleanup_db "$primary"
    rm -rf -- "$work"
}
trap cleanup EXIT HUP INT TERM
run_app() {
    dir=$1; net=$2; shift 2
    docker run --rm --name "$name-app" --label "moontrail.q1d.fixture=$nonce" --network "$net" --read-only --tmpfs /tmp:rw,nosuid,nodev,size=128m --cap-drop ALL --security-opt no-new-privileges -u "$(id -u):$(id -g)" -v "$old:/old-dist:ro" -v "$dist:/dist:ro" -v "$fixtures:/fixtures:ro" -v "$dir:/work:rw" -v "$dir/lane.json:/lane.json:ro" --entrypoint sh "$image" "$@"
}
db_net() {
    if [ "$driver" = sqlite ]; then printf none; else printf '%s-net' "$1"; fi
}
start_db() {
    label=$1; [ "$driver" != sqlite ] || return 0
    net="$label-net"; db="$label-db"
    docker network create --internal --label "moontrail.q1d.fixture=$nonce" "$net" >/dev/null
    if [ "$driver" = mysql ]; then
        docker run -d --name "$db" --label "moontrail.q1d.fixture=$nonce" --network "$net" --network-alias probe-db --tmpfs /var/lib/mysql:rw,size=768m -e MYSQL_ROOT_PASSWORD=synthetic-root-password -e MYSQL_DATABASE=probe -e MYSQL_USER=probe -e MYSQL_PASSWORD=synthetic-probe-password "$db_image" >/dev/null
        i=0
        until docker exec "$db" sh -c 'export MYSQL_PWD="$MYSQL_PASSWORD"; mysql -h127.0.0.1 -uprobe probe -e "SELECT 1"' >/dev/null 2>&1; do i=$((i+1)); [ "$i" -lt 100 ]; sleep 1; done
    else
        docker run -d --name "$db" --label "moontrail.q1d.fixture=$nonce" --network "$net" --network-alias probe-db --tmpfs /var/lib/postgresql:rw,size=768m -e PGDATA=/var/lib/postgresql/data -e POSTGRES_DB=probe -e POSTGRES_USER=probe -e POSTGRES_PASSWORD=synthetic-probe-password "$db_image" >/dev/null
        i=0
        until docker exec "$db" sh -c 'export PGPASSWORD="$POSTGRES_PASSWORD"; psql -h127.0.0.1 -U probe -d probe -c "SELECT 1"' >/dev/null 2>&1; do i=$((i+1)); [ "$i" -lt 100 ]; sleep 1; done
    fi
}
backup() {
    stage=$1
    clone="$work/$stage-copy"
    mkdir -m 700 "$clone"
    cp -a "$work/app" "$clone/app"
    cp "$work/lane.json" "$clone/"
    if [ "$driver" = sqlite ]; then
        run_app "$work" none -c 'php /fixtures/upgrade/sqlite-backup.php "$1"' sh "$stage"
        # VACUUM INTO consistent copy is distinct from copied application state.
        file="$work/$stage-backup.sqlite"
        cp "$file" "$clone/app/database/upgrade.sqlite"
        rm -f -- "$clone/app/database/upgrade.sqlite-wal" "$clone/app/database/upgrade.sqlite-shm"
    else
        file="$work/$stage-backup.sql"
        db="$primary-db"
        if [ "$driver" = mysql ]; then
            docker exec "$db" sh -c 'export MYSQL_PWD="$MYSQL_PASSWORD"; exec mysqldump --single-transaction --skip-comments --no-tablespaces -uprobe probe' > "$file"
        else
            docker exec "$db" sh -c 'export PGPASSWORD="$POSTGRES_PASSWORD"; exec pg_dump -U probe --no-owner --no-acl probe' > "$file"
        fi
    fi
    [ -s "$file" ]; chmod 600 "$file"
    printf '%s %s\n' "$stage" "$(sha256sum "$file" | cut -d' ' -f1)" >> "$evidence/backup-sha256.txt"
}
restore_db() {
    stage=$1
    if [ "$driver" = sqlite ]; then
        expected=$(awk -v stage="$stage" '$1==stage{print $2}' "$evidence/backup-sha256.txt")
        [ "$(sha256sum "$work/$stage-copy/app/database/upgrade.sqlite" | cut -d' ' -f1)" = "$expected" ]
        return
    fi
    start_db "$recovery"
    file="$work/$stage-backup.sql"; db="$recovery-db"
    expected=$(awk -v stage="$stage" '$1==stage{print $2}' "$evidence/backup-sha256.txt")
    [ "$(sha256sum "$file" | cut -d' ' -f1)" = "$expected" ]
    if [ "$driver" = mysql ]; then
        docker exec -i "$db" sh -c 'export MYSQL_PWD="$MYSQL_PASSWORD"; exec mysql -uprobe probe' < "$file"
    else
        docker exec -i "$db" sh -c 'export PGPASSWORD="$POSTGRES_PASSWORD"; exec psql -U probe -d probe -v ON_ERROR_STOP=1 -q' < "$file"
    fi
}
phase=dependency-preparation
run_app "$work" bridge /fixtures/upgrade/prepare.sh "$framework" "$skeleton" "$backend"
[ -f "$work/prepare.passed" ]
phase=old-runtime
start_db "$primary"
primary_net=$(db_net "$primary")
run_app "$work" "$primary_net" /fixtures/upgrade/setup-old.sh "$driver" "$backend"
[ -f "$work/old-check.passed" ]
phase=old-backup-and-restore
backup old
cp "$work/old-state.json" "$work/old-copy/"
restore_db old
run_app "$work/old-copy" "$(db_net "$recovery")" -c 'php /fixtures/upgrade/verify-old-install.php; php /fixtures/upgrade/fixture.php old-restore "$1" "$2"' sh "$driver" "$backend"
[ -f "$work/old-copy/old-restore.json" ]; cp "$work/old-copy/old-restore.json" "$evidence/"
cleanup_db "$recovery"; rm -rf -- "$work/old-copy"
# A second independently restored copy of the exact old backup executes the
# documented normal upgrade before the primary manual interruption scenario.
phase=ordinary-uninterrupted-upgrade
mkdir -m 700 "$work/old-copy"
cp -a "$work/app" "$work/old-copy/app"
cp -a "$work/home" "$work/composer-home" "$work/cache" "$work/plan" "$work/old.lock" "$work/lane.json" "$work/old-state.json" "$work/old-copy/"
if [ "$driver" = sqlite ]; then
    cp "$work/old-backup.sqlite" "$work/old-copy/app/database/upgrade.sqlite"
    rm -f -- "$work/old-copy/app/database/upgrade.sqlite-wal" "$work/old-copy/app/database/upgrade.sqlite-shm"
fi
restore_db old
run_app "$work/old-copy" "$(db_net "$recovery")" -c 'php /fixtures/upgrade/fixture.php old-verify "$1" "$2"; sh /fixtures/upgrade/upgrade-app.sh "$1" "$2" normal' sh "$driver" "$backend"
[ -f "$work/old-copy/normal-old-proof.json" ] && [ -f "$work/old-copy/normal-upgrade.json" ] && [ -f "$work/old-copy/first-new.json" ]
cp "$work/old-copy/normal-old-proof.json" "$work/old-copy/normal-upgrade.json" "$evidence/"
cp "$work/old-copy/first-new.json" "$evidence/normal-first-new.json"
cp "$work/old-copy/repeat-migrate.log" "$evidence/normal-repeat-migrate.log"
cleanup_db "$recovery"; rm -rf -- "$work/old-copy"
phase=upgrade-and-interruption
run_app "$work" "$primary_net" /fixtures/upgrade/upgrade-app.sh "$driver" "$backend"
backup interrupted
cp "$work/interrupt.json" "$work/interrupted-state.json" "$work/interrupted-copy/"
restore_db interrupted
phase=altered-frozen-restore
run_app "$work/interrupted-copy" "$(db_net "$recovery")" -c 'php /fixtures/upgrade/fixture.php changed-interrupt "$1" "$2"' sh "$driver" "$backend"
[ -f "$work/interrupted-copy/changed-interrupt.json" ]; cp "$work/interrupted-copy/changed-interrupt.json" "$evidence/"
cleanup_db "$recovery"; rm -rf -- "$work/interrupted-copy"
phase=resume-actual-upgrade
run_app "$work" "$primary_net" /fixtures/upgrade/resume-app.sh "$driver" "$backend"
backup stale
cp "$work/stale-manifest.json" "$work/stale-state.json" "$work/stale-copy/"
phase=candidate-confirmed-rollback-retention
run_app "$work" "$primary_net" -c 'cd /work/app; php /fixtures/upgrade/fixture.php new-finish "$1" "$2"; php artisan moontrail:prune --activity-only --days=90 --no-interaction; php /fixtures/upgrade/fixture.php new-after-prune "$1" "$2"' sh "$driver" "$backend"
[ -f "$work/latest-state.json" ]
backup latest
phase=stale-backup-recovery
cp "$work/latest-manifest.json" "$work/stale-copy/"
restore_db stale
run_app "$work/stale-copy" "$(db_net "$recovery")" -c 'php /fixtures/verify-dist.php; php /fixtures/upgrade/fixture.php stale-restore "$1" "$2"' sh "$driver" "$backend"
[ -f "$work/stale-copy/stale-restore.json" ]; cp "$work/stale-copy/stale-restore.json" "$evidence/"
cleanup_db "$recovery"; rm -rf -- "$work/stale-copy"
phase=latest-backup-recovery
cp "$work/latest-state.json" "$work/pre-restore-token" "$work/pruned-proof.private.json" "$work/latest-copy/"
restore_db latest
run_app "$work/latest-copy" "$(db_net "$recovery")" -c 'php /fixtures/verify-dist.php; php /fixtures/upgrade/fixture.php latest-restore "$1" "$2"' sh "$driver" "$backend"
[ -f "$work/latest-copy/latest-restore.json" ]; cp "$work/latest-copy/latest-restore.json" "$evidence/"
cleanup_db "$recovery"; rm -rf -- "$work/latest-copy"
phase=final-evidence
cp "$work/old-state.json" "$work/interrupt.json" "$work/interrupted-state.json" "$work/stale-state.json" "$work/upgrade.json" "$work/first-new.json" "$work/stale-manifest.json" "$work/latest-state.json" "$work/before-prune-manifest.json" "$work/latest-manifest.json" "$work/old-audit.json" "$work/new-audit.json" "$work/skeleton-metadata.json" "$evidence/"
cp "$work/old.lock" "$evidence/old.lock"
cp "$work/app/composer.lock" "$evidence/candidate.lock"
cp "$old/manifest.json" "$evidence/old-dist-manifest.json"
cp "$dist/manifest.json" "$evidence/candidate-dist-manifest.json"
printf '%s\n' "$image" > "$evidence/php-image.txt"
printf '%s\n' "$db_image" > "$evidence/db-image.txt"
printf PASS > "$evidence/status.txt"
echo "PASS genuine installed upgrade and both complete recovery paths $driver/$backend"
