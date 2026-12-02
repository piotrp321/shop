#!/bin/sh
set -u
S=$(cd "$(dirname "$0")/.." && pwd); E=$S/e992; O=$E/window3.txt
export IMG=perf4b-api-redis640:rc1
echo "== start $(TZ=Europe/Warsaw date +%H:%M) IMG=$IMG" >> "$O"
docker network create perf4b-t >/dev/null
docker run -d --name perf4b-pg --network perf4b-t --network-alias pg --env-file "$S/t/env" -e POSTGRES_USER=shop -e POSTGRES_DB=shop \
  --cpuset-cpus 8-15 --entrypoint sh postgres:18.6 -c 'export POSTGRES_PASSWORD="$PGPW"; exec docker-entrypoint.sh postgres -c max_connections=200' >/dev/null
docker run -d --name perf4b-redis --network perf4b-t --network-alias redis --cpuset-cpus 8-15 \
  "$(docker inspect perf-server-redis-1 --format '{{.Config.Image}}')" >/dev/null
sleep 8
for img in perf4b-api-redis640:rc1 perf4b-api-prod:ca64acce; do
  docker run -d --name p4s --network perf4b-t --cpuset-cpus 0-3 -v "$E/r7.php:/r/r7.php:ro" -v "$E/Caddyfile1:/etc/frankenphp/Caddyfile:ro" $img frankenphp run --config /etc/frankenphp/Caddyfile >/dev/null
  sleep 3
  c() { docker run --rm --network perf4b-t curlimages/curl:8.18.0 -s -m 10 -w ' [%{http_code}]' "http://p4s/r7.php?a=$1"; }
  echo "$img stale: $(c use) | $(c slow) | $(c use) | $(c use) | sleep2 | $(sleep 2; c use) || $(c fatal) | $(c use) | $(c use) | sleep2 | $(sleep 2; c use)" | tr '\n' ' ' >> "$O"; echo >> "$O"
  echo "  state=$(docker inspect p4s --format '{{.State.Status}}') maxexec=$(docker logs p4s 2>&1 | grep -ic 'maximum execution')" >> "$O"
  docker rm -f p4s >/dev/null
done
for i in 2 3; do $E/run3.sh control-lazy-pdo-persistent-$i "pdo=persistent&host=pg&m=both" 90s >> "$O" 2>&1; done
docker rm -f p4r perf4b-pg perf4b-redis >/dev/null 2>&1; docker network rm perf4b-t >/dev/null 2>&1
echo "== end $(TZ=Europe/Warsaw date +%H:%M)" >> "$O"
