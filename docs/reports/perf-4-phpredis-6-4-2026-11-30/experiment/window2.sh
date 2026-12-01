#!/bin/sh
# phpredis 6.4.0RC1 window: persistence per thread, load, refused Redis (Z11), stale replies, Redis restart and pause.
set -u
S=$(cd "$(dirname "$0")/.." && pwd); E=$S/e992; O=$E/window2.txt
export IMG=perf4b-api-redis640:rc1
echo "== start $(TZ=Europe/Warsaw date +%H:%M) IMG=$IMG" >> "$O"
docker network create perf4b-t >/dev/null
docker run -d --name perf4b-pg --network perf4b-t --network-alias pg --env-file "$S/t/env" -e POSTGRES_USER=shop -e POSTGRES_DB=shop \
  --cpuset-cpus 8-15 --entrypoint sh postgres:18.6 -c 'export POSTGRES_PASSWORD="$PGPW"; exec docker-entrypoint.sh postgres -c max_connections=200' >/dev/null
docker run -d --name perf4b-redis --network perf4b-t --network-alias redis --cpuset-cpus 8-15 \
  "$(docker inspect perf-server-redis-1 --format '{{.Config.Image}}')" >/dev/null
sleep 8
# 1. persistence in one thread
docker run -d --name p4s --network perf4b-t --cpuset-cpus 0-3 -v "$E/r5.php:/r/r5.php:ro" -v "$E/Caddyfile1:/etc/frankenphp/Caddyfile:ro" $IMG frankenphp run --config /etc/frankenphp/Caddyfile >/dev/null
sleep 3
for w in raw raw raw sym sym sym; do echo "persist-$w: $(docker run --rm --network perf4b-t curlimages/curl:8.18.0 -s -m 10 "http://p4s/r5.php?w=$w")" >> "$O"; done
docker rm -f p4s >/dev/null
R=$E/run3.sh
# 2. healthy load
$R healthy-shared-rp1-pdo-persistent "pdo=persistent&host=redis&m=shared&rp=1" 60s >> "$O" 2>&1
$R healthy-shared-rp1-pdo-persistent-b "pdo=persistent&host=redis&m=shared&rp=1" 60s >> "$O" 2>&1
$R healthy-shared-rp0-pdo-persistent "pdo=persistent&host=redis&m=shared&rp=0" 60s >> "$O" 2>&1
# 3. Z11: the lazy pair of today on a refused Redis, and the non-lazy shared persistent connection
$R control-lazy-pdo-persistent "pdo=persistent&host=pg&m=both" 90s >> "$O" 2>&1
for i in 1 2 3; do $R refused-shared-rp1-pdo-persistent-$i "pdo=persistent&host=pg&m=shared&rp=1" 90s >> "$O" 2>&1; done
# 4. stale replies after a request that died mid-call
"$E/stale.sh" >> "$O" 2>&1
# 5. Redis comes back: restart at 20 s, pause for 10 s at 20 s
$E/run3x.sh restart-shared-rp1 "pdo=persistent&host=redis&m=shared&rp=1" 60s 20 restart >> "$O" 2>&1
sleep 3
$E/run3x.sh pause-shared-rp1 "pdo=persistent&host=redis&m=shared&rp=1" 60s 20 pause10 >> "$O" 2>&1
docker rm -f p4r perf4b-pg perf4b-redis >/dev/null 2>&1; docker network rm perf4b-t >/dev/null 2>&1
echo "== end $(TZ=Europe/Warsaw date +%H:%M)" >> "$O"
