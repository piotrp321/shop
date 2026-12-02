#!/bin/bash
# PERF-4 variant A on the local `server` stack (perf-server): P1/P2 in topologies (a) and (b), W13, P3 (b), P10 for
# PostgreSQL and Elasticsearch, W14. Images: pa-api:a (branch, persistent) and pa-api:classic (the same image with
# app.database.persistent_connections: false, Containerfile.classic). Usage: pa.sh <phase>... (p1a p1b w13 p3b p10pg
# p10es w14, or all). One summary line per run goes to $O; k6 logs stay in $W/out.
set -u
W=${W:?scratch directory}; B=$W/b; O=$W/pa.txt; M=$(cd "$(dirname "$0")" && pwd)
NET=perf-server_default; PG=perf-server-postgres-1; RD=perf-server-redis-1; ES=perf-server-elasticsearch-1
CURL=curlimages/curl:8.11.1
K6="grafana/k6:2.3.0@sha256:2dd4756ec6e14e62778916e1eb850108e4b499304c02df56760fa0bdb0fba0b8"
ts() { TZ=Europe/Warsaw date +%H:%M:%S; }
log() { echo "$(ts) $*" | tee -a "$O"; }
start() { # start <a|classic>: API on cores 0-7, no tcp_tw_reuse (P1)
  docker rm -f p4-api >/dev/null 2>&1 || true
  docker run -d --name p4-api --network $NET --cpuset-cpus 0-7 -m 2g --memory-swap 2g --env-file "$W/api.env" pa-api:$1 >/dev/null
  for i in $(seq 1 60); do
    [ "$(docker run --rm --network $NET $CURL -s -o /dev/null -w '%{http_code}' http://p4-api/health 2>/dev/null)" = 200 ] && return 0; sleep 1
  done; log "p4-api $1 not ready"; return 1
}
apiip() { docker inspect p4-api --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}'; }
pgq() { docker exec $PG psql -U shop -d shop -Atc "$1"; }
backends() { pgq "select count(*) from pg_stat_activity where client_addr='$(apiip)'"; }
state() { docker inspect p4-api --format 'status={{.State.Status}} restarts={{.RestartCount}} oom={{.State.OOMKilled}}'; }
heap() { docker logs p4-api 2>&1 | grep -c -E 'zend_mm_heap|SIGSEGV|Segmentation|signal 11' || true; }
k6() { # k6 <label> <kind> <vus> <dur> [rate]: one summary line
  local l=$1; rm -f "$W/out/$l.json"
  docker run --rm --cpuset-cpus 8-15 --network $NET -v "$B:/b:ro" -v "$W/out:/out" -u "$(id -u):$(id -g)" -e HOME=/tmp \
    -e BASE=http://p4-api -e KIND=$2 -e VUS=$3 -e DUR=$4 -e RATE=${5:-} $K6 run --quiet --summary-export=/out/$l.json /b/bench.js >"$W/out/$l.log" 2>&1
  python3 "$M/sum.py" "$W/out/$l.json" "$W/out/$l.log"
}
cpusets() { for c in $PG $RD $ES; do docker update --cpuset-cpus "$1" $c >/dev/null; done; }

p1() { # p1 <a|b>: 3 paired repetitions, classic and A alternating, N=1 20 s and N=32 30 s
  [ "$1" = a ] && cpusets 8-15 || cpusets 0-7
  for r in 1 2 3; do for k in product cart_read cart_write; do for v in classic a; do
    start $v || continue; k6 warm $k 8 5s >/dev/null
    log "p1$1 r$r $k $v N=1 $(k6 p1$1-$r-$k-$v-1 $k 1 20s)"
    log "p1$1 r$r $k $v N=32 $(k6 p1$1-$r-$k-$v-32 $k 32 30s) backends=$(backends)"
  done; done; done
  cpusets 0-7
}
smoke() { start a && log "smoke product $(k6 smoke-p product 2 5s) cart_write $(k6 smoke-c cart_write 2 5s) backends=$(backends) $(state)"; }
w13() { # orders twice at once with one Idempotency-Key, then the checks of W13 (b/w13.sh of the preparation)
  for v in a classic; do
    start $v || continue; "$W/b/w13.sh" "$W/out/w13-before-$v.tsv"; MARK=$(date +%s); export MARK
    log "w13 $v $(k6 w13-$v order 8 60s)"
    log "w13 $v $("$W/b/w13.sh" "$W/out/w13-after-$v.tsv" | tr '\n' ' ') $(python3 "$M/stock.py" "$W/out/w13-before-$v.tsv" "$W/out/w13-after-$v.tsv")"
  done
}
p3b() { # every API backend terminated without a restart: 0 x 5xx afterwards, at most 16 backends
  for v in a classic; do
    start $v || continue; k6 warm product 32 10s >/dev/null; b0=$(backends)
    t=$(pgq "select count(pg_terminate_backend(pid)) from pg_stat_activity where client_addr='$(apiip)'")
    log "p3b $v backends=$b0 terminated=$t after: $(k6 p3b-$v product 32 30s) backends=$(backends) warn=$(docker logs p4-api 2>&1 | grep -c 'dead persistent database connection' || true) $(state)"
  done
}
fault() { # fault <on|off> <kind> <container> <port>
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
ready() { # wait until the dependency answers again
  for i in $(seq 1 300); do
    case $1 in
      pg) docker exec $PG pg_isready -q -U shop 2>/dev/null && return ;;
      es) docker exec $ES curl -s -o /dev/null -w '%{http_code}' localhost:9200/_cluster/health 2>/dev/null | grep -q 200 && return ;;
    esac; sleep 1
  done
}
p10() { # p10 <pg|es>: refuse 3 x 120 s, stop 180 s, pause 300 s, drop 3 x 600 s; A and classic alternating; N=32
  local dep=$1 c k p; [ $dep = pg ] && { c=$PG; k=product; p=5432; } || { c=$ES; k=listing; p=9200; }
  # FAULTS (kind seconds run; ...) selects runs, e.g. FAULTS='drop 600 1;drop 600 2' for a repeat
  local IFS=';'; local list=(${FAULTS:-refuse 120 1;refuse 120 2;refuse 120 3;stop 180 1;pause 300 1;drop 600 1;drop 600 2;drop 600 3}); unset IFS
  for f in "${list[@]}"; do
    set -- $f; for v in a classic; do
      start $v || continue; k6 warm $k 8 5s >/dev/null; T0=$(date -u +%Y-%m-%dT%H:%M:%SZ)
      # the fault is lifted on a timer, not after k6: requests hanging on a paused or silent dependency must not stretch it
      fault on $1 $c $p
      ( sleep $(($2 - 10)); docker run --rm --network $NET $CURL -s -m 5 -o /dev/null -w '%{http_code}' http://p4-api/health >"$W/out/health"; sleep 10; fault off $1 $c $p ) & fp=$!
      during=$(k6 p10$dep-$1-$3-$v $k 32 ${2}s); wait $fp; health=$(cat "$W/out/health"); ready $dep
      errno=$(docker logs p4-api --since $T0 2>&1 | grep -m1 -oE '(SQLSTATE\[[0-9A-Z]+\][^"]{0,80}|Connection refused|timed out|getaddrinfo[^"]{0,40}|Could not resolve[^"]{0,40})' | head -1)
      log "p10$dep $1#$3 $v during: $during health=$health errno='$errno' | back: $(k6 back-$dep-$1-$3-$v $k 32 30s) backends=$(backends) $(state) heap=$(heap)"
    done
  done
}
w14() { # 2 h at 70 % of the A throughput of P1 (a) at N=32: product and cart writes half each, orders 1/s; 12 x 10 min
  rp=$(python3 "$M/rate.py" "$O" product); rc=$(python3 "$M/rate.py" "$O" cart_write)
  start a || return; "$W/b/w13.sh" "$W/out/w14-before.tsv"; MARK=$(date +%s); export MARK
  log "w14 rates product=$rp cart_write=$rc order=1"
  for s in $(seq 1 12); do
    k6 w14-$s-p product 64 600s $rp >"$W/out/w14-$s-p.txt" & k6 w14-$s-c cart_write 64 600s $rc >"$W/out/w14-$s-c.txt" &
    k6 w14-$s-o order 8 600s 1 >"$W/out/w14-$s-o.txt" & wait
    log "w14 s$s product: $(cat "$W/out/w14-$s-p.txt") | cart_write: $(cat "$W/out/w14-$s-c.txt") | order: $(cat "$W/out/w14-$s-o.txt") | mem=$(docker stats --no-stream --format '{{.MemUsage}}' p4-api) backends=$(backends) pg_mem=$(docker stats --no-stream --format '{{.MemUsage}}' $PG) failed=$(pgq "select count(*) from messenger_messages where queue_name='failed'") queues=$(pgq "select count(*) from messenger_messages") $(state) heap=$(heap)"
  done
  log "w14 W13 $("$W/b/w13.sh" "$W/out/w14-after.tsv" | tr '\n' ' ') $(python3 "$M/stock.py" "$W/out/w14-before.tsv" "$W/out/w14-after.tsv")"
}
mkdir -p "$W/out"; trap 'cpusets 0-7' EXIT
[ "${1:-}" = all ] && set -- p1a p1b w13 p3b p10pg p10es w14
log "== pa.sh $* image $(docker inspect pa-api:a --format '{{.Id}}' | cut -c8-19) host load $(uptime | sed 's/.*averages*: //')"
for ph in "$@"; do case $ph in p1a) p1 a ;; p1b) p1 b ;; p10pg) p10 pg ;; p10es) p10 es ;; *) $ph ;; esac; done
docker rm -f p4-api >/dev/null 2>&1; log "== end"
