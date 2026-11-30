#!/bin/sh
# #992 experiment window: private network, PostgreSQL and Redis, then the matrix of run3.sh, then cleanup.
set -u
S=$(cd "$(dirname "$0")/.." && pwd); E=$S/e992; O=$E/window.txt
echo "== start $(TZ=Europe/Warsaw date +%H:%M)" >> "$O"
docker network create perf4b-t >/dev/null
docker run -d --name perf4b-pg --network perf4b-t --network-alias pg --env-file "$S/t/env" -e POSTGRES_USER=shop -e POSTGRES_DB=shop \
  --cpuset-cpus 8-15 --entrypoint sh postgres:18.6 -c 'export POSTGRES_PASSWORD="$PGPW"; exec docker-entrypoint.sh postgres -c max_connections=200' >/dev/null
docker run -d --name perf4b-redis --network perf4b-t --network-alias redis --cpuset-cpus 8-15 \
  "$(docker inspect perf-server-redis-1 --format '{{.Config.Image}}')" >/dev/null
sleep 8
R=$E/run3.sh
# healthy Redis: new connections per request
$R healthy-shared-rp1-pdo-persistent "pdo=persistent&host=redis&m=shared&rp=1" 60s >> "$O" 2>&1
$R healthy-shared-rp1-pdo-plain "pdo=plain&host=redis&m=shared&rp=1" 60s >> "$O" 2>&1
$R healthy-shared-rp0-pdo-plain "pdo=plain&host=redis&m=shared&rp=0" 60s >> "$O" 2>&1
# refused Redis (pg has nothing on 6379): the crash of Z11
$R control-lazy-pdo-persistent "pdo=persistent&host=pg&m=both" 90s >> "$O" 2>&1
for i in 1 2 3; do $R refused-shared-rp1-pdo-persistent-$i "pdo=persistent&host=pg&m=shared&rp=1" 90s >> "$O" 2>&1; done
$R refused-shared-rp1-pdo-plain "pdo=plain&host=pg&m=shared&rp=1" 90s >> "$O" 2>&1
"$E/stale.sh" >> "$O" 2>&1
docker rm -f p4r perf4b-pg perf4b-redis >/dev/null 2>&1; docker network rm perf4b-t >/dev/null 2>&1
echo "== end $(TZ=Europe/Warsaw date +%H:%M)" >> "$O"
