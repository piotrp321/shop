#!/bin/sh
# start.sh <variant>: classic | persistent | persistent-redis | worker. One container p4-api in the network of the stack
# perf-server, on the CPUs of the stack (0-7) with the memory limit of the API (2 GiB). Waits for /health.
set -eu
S=$(cd "$(dirname "$0")" && pwd); V=$1
IMG=perf4b-proto:$V; X=""
if [ "$V" = worker ]; then IMG=perf4b-proto:classic; X="-v $S/Caddyfile.worker:/etc/frankenphp/Caddyfile:ro"; fi
docker rm -f p4-api >/dev/null 2>&1 || true
docker run -d --name p4-api --network perf-server_default --cpuset-cpus 0-7 -m 2g --memory-swap 2g --sysctl net.ipv4.tcp_tw_reuse=1 --sysctl "net.ipv4.ip_local_port_range=1024 65000" --env-file "$S/../api.env" ${EXTRA:-} $X "$IMG" >/dev/null
for i in $(seq 1 60); do
  c=$(docker run --rm --network perf-server_default curlimages/curl:8.11.1 -s -o /dev/null -w '%{http_code}' http://p4-api/health 2>/dev/null || true)
  [ "$c" = 200 ] && { echo "p4-api $V ready"; exit 0; }; sleep 1
done
echo "p4-api $V not ready" >&2; docker logs p4-api 2>&1 | tail -20 >&2; exit 1
