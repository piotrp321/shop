#!/bin/sh
# run.sh <label> <kind> <vus> [dur]: measures the running container p4-api (one variant at a time) with k6 on CPUs 8-15.
# Prints one TSV line: throughput, latency, failures, CPU per request of the API, Postgres, Redis and Elasticsearch,
# new Redis connections per request and the peak of TIME_WAIT sockets of the API towards Redis and Postgres.
set -eu
S=$(cd "$(dirname "$0")" && pwd); L=$1 K=$2 N=$3 D=${4:-30s}
mkdir -p "$S/out"; rm -f "$S/out/s.json"
cpu() { docker exec "$1" sh -c 'grep usage_usec /sys/fs/cgroup/cpu.stat | head -1 | cut -d" " -f2'; }
rconn() { docker exec perf-server-redis-1 redis-cli info stats | tr -d '\r' | awk -F: '/^total_connections_received/{print $2}'; }
tw() { docker exec p4-api sh -c "awk '\$4==\"06\"{split(\$3,a,\":\"); print a[2]}' /proc/net/tcp /proc/net/tcp6" | awk '$1=="18EB"{r++} $1=="1538"{p++} END{printf "%d %d\n", r+0, p+0}'; }
( m_r=0; m_p=0; while [ ! -f "$S/out/stop" ]; do set -- $(tw); [ "$1" -gt "$m_r" ] && m_r=$1; [ "$2" -gt "$m_p" ] && m_p=$2; echo "$m_r $m_p" > "$S/out/tw"; sleep 1; done ) &
rm -f "$S/out/stop"; echo "0 0" > "$S/out/tw"; trap 'touch "$S/out/stop"' EXIT
T0=$(date -u +%Y-%m-%dT%H:%M:%SZ)
A0=$(cpu p4-api); P0=$(cpu perf-server-postgres-1); R0=$(cpu perf-server-redis-1); E0=$(cpu perf-server-elasticsearch-1); C0=$(rconn)
RC=0
docker run --rm --cpuset-cpus 8-15 --network perf-server_default -v "$S:/b:ro" -v "$S/out:/out" -u "$(id -u):$(id -g)" -e HOME=/tmp \
  -e BASE=http://p4-api -e KIND=$K -e VUS=$N -e DUR=$D \
  grafana/k6:2.3.0@sha256:2dd4756ec6e14e62778916e1eb850108e4b499304c02df56760fa0bdb0fba0b8 run --quiet --summary-export=/out/s.json /b/bench.js >"$S/out/k6-$L-$K-$N.log" 2>&1 || RC=$?
A1=$(cpu p4-api); P1=$(cpu perf-server-postgres-1); R1=$(cpu perf-server-redis-1); E1=$(cpu perf-server-elasticsearch-1); C1=$(rconn)
touch "$S/out/stop"; sleep 1.2; TW=$(cat "$S/out/tw")
WARN=$(docker logs p4-api --since "$T0" 2>&1 | grep -c -E 'Cannot assign requested address|rate limit.*(off|fail)|RedisException|lock.*fail' || true)
if [ "$RC" -ne 0 ] || [ ! -s "$S/out/s.json" ]; then echo "run.sh: k6 failed (exit $RC) for $L $K N=$N; see out/k6-$L-$K-$N.log" >&2; tail -5 "$S/out/k6-$L-$K-$N.log" >&2; exit 1; fi
python3 - "$S/out/s.json" <<PY
import json,sys
d=json.load(open(sys.argv[1])); m=d['metrics']
dur=m.get('http_req_duration{name:order}') or m['http_req_duration']
reqs=m['http_reqs']['count']; fails=m.get('checks',{}).get('fails',0)
f=lambda a,b: (b-a)/1000/reqs
extra=' '.join(f"{k}={int(m[k]['count'])}" for k in ('orders_placed','orders_replayed_same_id','orders_duplicate_mismatch') if k in m)
print(f"$L\t$K\tN=$N\treq/s={m['http_reqs']['rate']:.1f}\tit/s={m['iterations']['rate']:.1f}\tp50={dur['med']:.1f}\tp95={dur['p(95)']:.1f}\tp99={dur['p(99)']:.1f}\tfails={fails}\tcpu_api_ms={f($A0,$A1):.2f}\tcpu_pg_ms={f($P0,$P1):.2f}\tcpu_redis_ms={f($R0,$R1):.3f}\tcpu_es_ms={f($E0,$E1):.2f}\tredis_conn_per_req={($C1-$C0)/reqs:.2f}\ttw_peak_redis_pg=$TW\tlog_warn=$WARN\tn={reqs} {extra}")
PY
