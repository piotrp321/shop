#!/bin/bash
# run.sh <tag> <round>: one measured pass of image sfopt-store-prod:<tag> (1 CPU) on the sfopt stack.
set -euo pipefail
S=$(dirname "$0"); tag=$1; round=$2; name=sfopt-prof-$tag
docker rm -f $name >/dev/null 2>&1 || true
docker exec sfopt-redis-cache-1 sh -c 'redis-cli --no-auth-warning -a "$REDIS_CACHE_PASSWORD" flushdb' >/dev/null
docker run -d --name $name --cpus=1 --network sfopt_default -p 127.0.0.1:18690:3000 --env-file $S/prof.env sfopt-store-prod:$tag >/dev/null
for i in $(seq 1 60); do [ "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:18690/favicon.ico)" = 200 ] && break; sleep 1; done
for p in "/?utm_source=warm" "/szukaj?q=narty&utm_source=warm" "/c/rower?utm_source=warm" "/?utm_source=warm2" "/szukaj?q=kijki&utm_source=warm"; do curl -s -o /dev/null "http://127.0.0.1:18690$p"; done
sleep 2
python3 -I $S/measure.py $name 18690 $S/plan-1205.json $S/res-$tag-$round.json
docker rm -f $name >/dev/null
