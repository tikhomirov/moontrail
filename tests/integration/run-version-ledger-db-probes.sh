#!/bin/sh
set -eu
root=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
export MOONTRAIL_SOURCE_RUN_ID=${MOONTRAIL_SOURCE_RUN_ID:-moontrail-source-$$}
for driver in mysql pgsql; do
 net="moontrail-v1a-probe-${driver}-$$"
 db="moontrail-v1a-db-${driver}-$$"
 cleanup() {
  owner=$(docker inspect --format '{{ index .Config.Labels "moontrail.source.fixture" }}' "$db" 2>/dev/null || true)
  if [ "$owner" = "$MOONTRAIL_SOURCE_RUN_ID" ]; then docker rm -f "$db" >/dev/null 2>&1 || true; fi
  owner=$(docker network inspect --format '{{ index .Labels "moontrail.source.fixture" }}' "$net" 2>/dev/null || true)
  if [ "$owner" = "$MOONTRAIL_SOURCE_RUN_ID" ]; then docker network rm "$net" >/dev/null 2>&1 || true; fi
 }
 trap cleanup EXIT INT TERM
 docker network create --internal --label "moontrail.source.fixture=$MOONTRAIL_SOURCE_RUN_ID" "$net" >/dev/null
 if [ "$driver" = mysql ]; then
  docker run -d --name "$db" --label "moontrail.source.fixture=$MOONTRAIL_SOURCE_RUN_ID" --network "$net" --network-alias probe-db --tmpfs /var/lib/mysql:rw,size=768m -e MYSQL_ROOT_PASSWORD=synthetic-root-password -e MYSQL_DATABASE=probe -e MYSQL_USER=probe -e MYSQL_PASSWORD=synthetic-probe-password "${MOONTRAIL_MYSQL_IMAGE:-mysql:8.0}" >/dev/null
  i=0; until docker exec "$db" mysqladmin ping -h127.0.0.1 --silent >/dev/null 2>&1; do i=$((i+1)); test "$i" -lt 100; sleep 1; done
 else
  docker run -d --name "$db" --label "moontrail.source.fixture=$MOONTRAIL_SOURCE_RUN_ID" --network "$net" --network-alias probe-db --tmpfs /var/lib/postgresql:rw,size=768m -e PGDATA=/var/lib/postgresql/data -e POSTGRES_DB=probe -e POSTGRES_USER=probe -e POSTGRES_PASSWORD=synthetic-probe-password "${MOONTRAIL_PGSQL_IMAGE:-postgres:alpine}" >/dev/null
  i=0; until docker exec "$db" pg_isready -h127.0.0.1 -U probe -d probe >/dev/null 2>&1; do i=$((i+1)); test "$i" -lt 100; sleep 1; done
 fi
 sh "$root/run-version-ledger-probe.sh" "$driver" "$net"
 cleanup
 trap - EXIT INT TERM
done
