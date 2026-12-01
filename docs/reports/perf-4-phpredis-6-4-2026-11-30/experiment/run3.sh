#!/bin/sh
# One run: fresh p4r with r3.php (16 threads, cores 0-7), k6 N=32 on cores 8-15, then Redis connections and the state.
# Usage: run3.sh <label> <query> <duration>
set -u
S=$(cd "$(dirname "$0")/.." && pwd); E=$S/e992
docker rm -f p4r >/dev/null 2>&1
docker run -d --name p4r --network perf4b-t --cpuset-cpus 0-7 --env-file "$S/t/env" \
  -v "$E/r3.php:/r/r3.php:ro" -v "$S/r/Caddyfile:/etc/frankenphp/Caddyfile:ro" \
  "${IMG:-perf4b-api-prod:ca64acce}" frankenphp run --config /etc/frankenphp/Caddyfile >/dev/null
sleep 3
before=$(docker exec perf4b-redis redis-cli info stats | tr -d '\r' | awk -F: '/^total_connections_received/{print $2}')
res=$(docker run --rm --cpuset-cpus 8-15 --network perf4b-t -v "$E:/e:ro" -e HOST=p4r -e "Q=$2" -e VUS=32 -e "DUR=$3" \
  grafana/k6:2.3.0@sha256:2dd4756ec6e14e62778916e1eb850108e4b499304c02df56760fa0bdb0fba0b8 run -q /e/bench3.js 2>&1 | grep -E 'http_reqs\.|checks\.|✓|✗' | tr -s ' ' | tr '\n' ';')
after=$(docker exec perf4b-redis redis-cli info stats | tr -d '\r' | awk -F: '/^total_connections_received/{print $2}')
clients=$(docker exec perf4b-redis redis-cli info clients | tr -d '\r' | awk -F: '/^connected_clients/{print $2}')
st=$(docker inspect p4r --format '{{.State.Status}} {{.State.ExitCode}}')
heap=$(docker logs p4r 2>&1 | grep -c 'zend_mm_heap')
echo "$1 | q=$2 | state=$st zend_mm_heap=$heap | redis_new_conns=$((after - before)) clients_after=$clients | $res"
