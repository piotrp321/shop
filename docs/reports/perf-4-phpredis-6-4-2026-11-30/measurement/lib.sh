# Shared helpers of the #992 measurements (P9-P11). Sourced. Container p4-api in perf-server_default, no tcp_tw_reuse.
S=/private/tmp/claude-501/-Users-pp-Development-claude-shop--claude-worktrees-naprawa-990-117b23/33b9b251-9bce-4c82-8a89-f43bb6f0f2bd/scratchpad
P=$S/p; B=$S/b; R=perf-server-redis-1; NET=perf-server_default
CURL="curlimages/curl:8.11.1"
K6="grafana/k6:2.3.0@sha256:2dd4756ec6e14e62778916e1eb850108e4b499304c02df56760fa0bdb0fba0b8"
ts() { TZ=Europe/Warsaw date +%H:%M:%S; }
start() { # start <classic|persistent> [extra docker args]
  V=$1; shift
  docker rm -f p4-api >/dev/null 2>&1 || true
  docker run -d --name p4-api --network $NET --cpuset-cpus 0-7 -m 2g --memory-swap 2g --env-file "$S/api.env" "$@" n992-proto:$V >/dev/null
  for i in $(seq 1 60); do
    c=$(docker run --rm --network $NET $CURL -s -o /dev/null -w '%{http_code}' http://p4-api/health 2>/dev/null || true)
    [ "$c" = 200 ] && { echo "$(ts) p4-api $V ready"; return 0; }; sleep 1
  done; echo "p4-api $V not ready" >&2; docker logs p4-api 2>&1 | tail -20 >&2; return 1
}
apiip() { docker inspect p4-api --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}'; }
rstat() { docker exec $R redis-cli info stats | tr -d '\r' | awk -F: '/^total_connections_received/{print $2}'; }
rclients() { ip=$(apiip); docker exec $R redis-cli client list | grep -c "addr=$ip:" || true; }
state() { docker inspect p4-api --format 'status={{.State.Status}} restarts={{.RestartCount}} exit={{.State.ExitCode}} oom={{.State.OOMKilled}}'; }
heap() { docker logs p4-api 2>&1 | grep -c -E 'zend_mm_heap|SIGSEGV|Segmentation|signal 11' || true; }
k6run() { # k6run <label> <dur> [kind]: cart_write N=32; prints req, 2xx-fails, req/s
  _l=$1 _d=$2 _k=${3:-cart_write}; mkdir -p "$P/out"; rm -f "$P/out/$_l.json"
  docker run --rm --cpuset-cpus 8-15 --network $NET -v "$B:/b:ro" -v "$P/out:/out" -u "$(id -u):$(id -g)" -e HOME=/tmp \
    -e BASE=http://p4-api -e KIND=$_k -e VUS=32 -e DUR=$_d $K6 run --quiet --summary-export=/out/$_l.json /b/bench.js >"$P/out/$_l.log" 2>&1 || true
  python3 - "$P/out/$_l.json" <<'PY'
import json,sys
try: m=json.load(open(sys.argv[1]))['metrics']
except Exception as e: print("k6 no summary", e); sys.exit()
d=m['http_req_duration']; c=m.get('checks',{})
print(f"req={int(m['http_reqs']['count'])} rps={m['http_reqs']['rate']:.0f} non200={int(c.get('fails',0))} p50={d['med']:.0f}ms p99={d['p(99)']:.0f}ms")
PY
}
limit429() { # 31 cart creations from one new address: expect 30 x 201 then 429 (guest_cart_create, limit 30)
  a="10.250.$((RANDOM%250)).$((RANDOM%250+1))"
  docker run --rm --network $NET --entrypoint sh $CURL -c "for i in \$(seq 1 31); do curl -s -o /dev/null -w '%{http_code}\n' -X POST -H 'Content-Type: application/json' -H 'CF-Connecting-IP: $a' -d '{}' http://p4-api/api/v1/guest-carts; done" | sort | uniq -c | tr -s ' \n' ' '
}
ipt() { docker run --rm --cap-add NET_ADMIN --network container:$R n992-ipt iptables "$@"; }
warns() { docker logs p4-api --since "$1" 2>&1 | grep -c -E "$2" || true; }
rages() { ip=$(apiip); docker exec $R redis-cli client list | grep "addr=$ip:" | sed -E 's/.* age=([0-9]+).*/\1/' | sort -n | awk 'NR==1{mn=$1} {mx=$1} END{printf "clients=%d age_min=%ss age_max=%ss", NR, mn, mx}'; }
apiest() { docker exec p4-api sh -c "awk '\$4==\"01\"{split(\$3,a,\":\"); print a[2]}' /proc/net/tcp /proc/net/tcp6" | grep -c 18EB || true; }
