#!/bin/bash
# E5: a long mixed run (product, listing, cart write, order) on one mode; every minute the memory of the container,
# the backends of Postgres, the Redis clients, the restarts and crashes of the worker threads.
# Usage: e5.sh <mode> <minutes>
set -u
X=$(cd "$(dirname "$0")" && pwd); . "$X/lib.sh"; M=$1; MIN=$2; O=$X/out/e5-$M.txt
K6="grafana/k6:2.3.0@sha256:2dd4756ec6e14e62778916e1eb850108e4b499304c02df56760fa0bdb0fba0b8"
log() { echo "$(TZ=Europe/Warsaw date +%H:%M:%S) $*" | tee -a "$O"; }
k6() {
  docker run --rm --network fpworker_default -v "$X/b:/b:ro" -v "$X/out:/out" -u "$(id -u):$(id -g)" -e HOME=/tmp \
    -e BASE=http://fpw-api -e KIND=$2 -e VUS=$3 -e DUR=${MIN}m -e TIMEOUT=20s $K6 run --quiet --summary-export=/out/e5-$M-$1.json /b/bench.js >"$X/out/e5-$M-$1.log" 2>&1
  python3 "$X/b/sum.py" "$X/out/e5-$M-$1.json" "$X/out/e5-$M-$1.log" | sed "s/^/$1 /" >>"$O"
}
rclients() { docker exec -e REDISCLI_AUTH="$(grep '^REDIS_PASSWORD=' "$X/api.env" | cut -d= -f2-)" fpworker-redis-1 redis-cli info clients | grep connected_clients | tr -d '\r'; }
sample() { log "$1 mem=$(docker stats --no-stream --format '{{.MemUsage}}' fpw-api | cut -d/ -f1) backends=$(backends) $(rclients) $(metric 'worker_(crashes|restarts)' | sed 's/{worker="\/app\/public\/index.php"}//g')"; }
: >"$O"
"$X/start.sh" "$M" >/dev/null || exit 1
unlimit; sample idle
k6 product product 8 & k6 listing listing 4 & k6 cart cart_write 8 & k6 order order 2 &
for i in $(seq 1 "$MIN"); do sleep 60; sample "min$i"; done
wait; sleep 3; sample end
log "heap=$(docker logs fpw-api 2>&1 | grep -c 'zend_mm_heap') segv=$(docker logs fpw-api 2>&1 | grep -ci 'segmentation') restarts=$(docker inspect fpw-api --format '{{.RestartCount}} oom={{.State.OOMKilled}} {{.State.Status}}')"
