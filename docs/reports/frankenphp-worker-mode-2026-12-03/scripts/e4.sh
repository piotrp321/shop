#!/bin/bash
# E4 (adapted from docs/reports/perf-4-variant-a-2026-12-01/measurement/p10-pconn.sh): a dependency fails under load on
# the worker mode, then returns. Per fault: k6 during, the first /health after the return, 30 s of k6 after, the backends
# of Postgres, the crashes and restarts of the worker threads, a corrupted heap in the log, the state of the container.
# Usage: e4.sh <mode> 'pg refuse 30;es stop 30;...'
set -u
X=$(cd "$(dirname "$0")" && pwd); . "$X/lib.sh"; O=$X/out/e4.txt
K6="grafana/k6:2.3.0@sha256:2dd4756ec6e14e62778916e1eb850108e4b499304c02df56760fa0bdb0fba0b8"
log() { echo "$(TZ=Europe/Warsaw date +%H:%M:%S) $*" | tee -a "$O"; }
k6() {
  rm -f "$X/out/$1.json"
  docker run --rm --network fpworker_default -v "$X/b:/b:ro" -v "$X/out:/out" -u "$(id -u):$(id -g)" -e HOME=/tmp \
    -e BASE=http://fpw-api -e KIND=$2 -e VUS=$3 -e DUR=$4 -e TIMEOUT=20s $K6 run --quiet --summary-export=/out/$1.json /b/bench.js >"$X/out/$1.log" 2>&1
  python3 "$X/b/sum.py" "$X/out/$1.json" "$X/out/$1.log"
}
fault() {
  local ipt="docker run --rm --cap-add NET_ADMIN --network container:$3 n992-ipt iptables"
  case $1-$2 in
    on-refuse) $ipt -I INPUT -p tcp --dport $4 -j REJECT --reject-with tcp-reset ;;
    off-refuse) $ipt -D INPUT -p tcp --dport $4 -j REJECT --reject-with tcp-reset ;;
    on-drop) $ipt -I INPUT -p tcp --dport $4 -j DROP ;;
    off-drop) $ipt -D INPUT -p tcp --dport $4 -j DROP ;;
    on-stop) docker stop $3 >/dev/null ;;
    off-stop) docker start $3 >/dev/null ;;
    on-pause) docker pause $3 >/dev/null ;;
    off-pause) docker unpause $3 >/dev/null ;;
  esac
}
ready() {
  for i in $(seq 1 300); do
    case $1 in
      pg) docker exec fpworker-postgres-1 pg_isready -q -U postgres 2>/dev/null && return ;;
      es) docker exec fpworker-elasticsearch-1 curl -s -o /dev/null -w '%{http_code}' localhost:9200/_cluster/health 2>/dev/null | grep -q 200 && return ;;
      redis) docker exec fpworker-redis-1 redis-cli ping 2>/dev/null | grep -q -E 'PONG|NOAUTH' && return ;;
    esac; sleep 1
  done
}
heap() { docker logs fpw-api 2>&1 | grep -c -E 'zend_mm_heap|SIGSEGV|Segmentation|signal 11' || true; }
state() { docker inspect fpw-api --format 'status={{.State.Status}} restarts={{.RestartCount}} oom={{.State.OOMKilled}}'; }
"$X/start.sh" "$1" >/dev/null || exit 1
log "== e4 mode=$1 image=$(docker inspect fpw-api --format '{{.Image}}' | cut -c8-19) load $(uptime | sed 's/.*averages*: //')"
IFS=';' read -ra list <<< "$2"
for f in "${list[@]}"; do
  read -r dep kind secs <<< "$f"
  case $dep in pg) c=fpworker-postgres-1; p=5432; k=product; v=32;; es) c=fpworker-elasticsearch-1; p=9200; k=listing; v=8;; redis) c=fpworker-redis-1; p=6379; k=cart_write; v=32;; esac
  unlimit 2>/dev/null; k6 warm $k $v 5s >/dev/null; T0=$(date -u +%Y-%m-%dT%H:%M:%SZ); b0=$(backends)
  fault on $kind $c $p; ( sleep $secs; fault off $kind $c $p ) & fp=$!
  during=$(k6 e4-$dep-$kind $k $v ${secs}s); wait $fp; ready $dep; sleep 2
  first=$(docker run --rm --network fpworker_default curlimages/curl:8.11.1 -s -m 60 -o /dev/null -w '%{http_code}/%{time_total}' http://fpw-api/health)
  back=$(k6 back-$dep-$kind $k $v 30s)
  log "$dep $kind ${secs}s backends0=$b0 | during: $during | first_health=$first | back: $back | backends=$(backends) $(metric 'worker_(crashes|restarts)') $(state) heap=$(heap)"
done
log "== end"
