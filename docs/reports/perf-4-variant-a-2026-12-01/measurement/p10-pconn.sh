#!/bin/bash
# P10 of PERF-4 variant A on the own stack `pconn` (adapted from docs/reports/perf-4-variant-a-2026-12-01/measurement/pa.sh).
# Usage: W=<dir> FAULTS='drop 600 1;...' p10.sh <pg|es>
set -u
W=${W:?}; B=$W/b; O=$W/p10.txt; M=$W
NET=pconn_default; PG=pconn-postgres-1; ES=pconn-elasticsearch-1
CURL=curlimages/curl:8.11.1
K6="grafana/k6:2.3.0@sha256:2dd4756ec6e14e62778916e1eb850108e4b499304c02df56760fa0bdb0fba0b8"
ts() { TZ=Europe/Warsaw date +%H:%M:%S; }
log() { echo "$(ts) $*" | tee -a "$O"; }
start() {
  docker rm -f pconn-p4 >/dev/null 2>&1 || true
  docker run -d --name pconn-p4 --network $NET --network-alias pconn-p4 -m 2g --memory-swap 2g --env-file "$W/api.env" pconn-api-prod:$1 >/dev/null
  for i in $(seq 1 90); do
    [ "$(docker run --rm --network $NET $CURL -s -o /dev/null -w '%{http_code}' http://pconn-p4/health 2>/dev/null)" = 200 ] && return 0; sleep 1
  done; log "pconn-p4 $1 not ready"; return 1
}
apiip() { docker inspect pconn-p4 --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}'; }
pgq() { docker exec $PG psql -U shop -d shop -Atc "$1"; }
backends() { pgq "select count(*) from pg_stat_activity where client_addr='$(apiip)'" 2>/dev/null; }
state() { docker inspect pconn-p4 --format 'status={{.State.Status}} restarts={{.RestartCount}} oom={{.State.OOMKilled}}'; }
heap() { docker logs pconn-p4 2>&1 | grep -c -E 'zend_mm_heap|SIGSEGV|Segmentation|signal 11' || true; }
k6() {
  local l=$1; rm -f "$W/out/$l.json"
  docker run --rm --network $NET -v "$B:/b:ro" -v "$W/out:/out" -u "$(id -u):$(id -g)" -e HOME=/tmp \
    -e BASE=http://pconn-p4 -e KIND=$2 -e VUS=$3 -e DUR=$4 -e TIMEOUT=${TIMEOUT:-60s} $K6 run --quiet --summary-export=/out/$l.json /b/bench.js >"$W/out/$l.log" 2>&1
  python3 "$M/sum.py" "$W/out/$l.json" "$W/out/$l.log"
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
      pg) docker exec $PG pg_isready -q -U shop 2>/dev/null && return ;;
      es) docker exec $ES curl -s -o /dev/null -w '%{http_code}' localhost:9200/_cluster/health 2>/dev/null | grep -q 200 && return ;;
    esac; sleep 1
  done
}
# health probe every 15 s during the fault: does a route without the dependency answer, and how long it takes
probe() { while :; do docker run --rm --network $NET $CURL -s -m 20 -o /dev/null -w '%{http_code}/%{time_total} ' http://pconn-p4/health >>"$W/out/probe" 2>/dev/null; sleep 15; done; }
p10() {
  local dep=$1 c k p; [ $dep = pg ] && { c=$PG; k=product; p=5432; } || { c=$ES; k=listing; p=9200; }
  local IFS=';'; local list=(${FAULTS:?}); unset IFS
  for f in "${list[@]}"; do
    set -- $f; for v in ${MODES:-a classic}; do
      start $v || continue; k6 warm $k 8 5s >/dev/null; T0=$(date -u +%Y-%m-%dT%H:%M:%SZ); b0=$(backends)
      : >"$W/out/probe"; fault on $1 $c $p; probe & pp=$!
      ( sleep $2; fault off $1 $c $p ) & fp=$!
      during=$(k6 p10$dep-$1-$3-$v $k 32 ${2}s); wait $fp; kill $pp 2>/dev/null; wait $pp 2>/dev/null
      tback=$(date +%s); ready $dep
      # the first request after the return: how long until the API answers again
      first=$(docker run --rm --network $NET $CURL -s -m 900 -o /dev/null -w '%{http_code}/%{time_total}' "http://pconn-p4/health")
      lag=$(( $(date +%s) - tback ))
      errno=$(docker logs pconn-p4 --since $T0 2>&1 | grep -m1 -oE '(SQLSTATE\[[0-9A-Z]+\][^"]{0,80}|Connection refused|timed out|getaddrinfo[^"]{0,40}|Could not resolve[^"]{0,40})' | head -1)
      warn=$(docker logs pconn-p4 --since $T0 2>&1 | grep -c 'dead persistent database connection' || true)
      log "p10$dep $1#$3 $v backends0=$b0 during: $during probe=[$(cat "$W/out/probe")] first_health_after=$first lag=${lag}s errno='$errno' warn=$warn | back: $(k6 back-$dep-$1-$3-$v $k 32 30s) backends=$(backends) $(state) heap=$(heap)"
    done
  done
}
mkdir -p "$W/out"
log "== p10.sh $* FAULTS=$FAULTS image a=$(docker inspect pconn-api-prod:a --format '{{.Id}}' | cut -c8-19) host load $(uptime | sed 's/.*averages*: //')"
p10 "$1"
[ -n "${KEEP:-}" ] || docker rm -f pconn-p4 >/dev/null 2>&1; log "== end"
