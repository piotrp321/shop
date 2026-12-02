#!/bin/sh
# One reproduction run: fresh p4r container with r2.php, k6 on the other cores, then the exit state of p4r.
# Usage: run2.sh <label> <query> <duration>
set -u
S=$(cd "$(dirname "$0")/.." && pwd)
docker rm -f p4r >/dev/null 2>&1
docker run -d --name p4r --network perf4b-t --cpuset-cpus 0-7 --env-file "$S/t/env" \
  -v "$S/r/r2.php:/r/r2.php:ro" -v "$S/r/Caddyfile:/etc/frankenphp/Caddyfile:ro" \
  perf4b-api-prod:ca64acce frankenphp run --config /etc/frankenphp/Caddyfile >/dev/null
sleep 3
docker run --rm --cpuset-cpus 8-15 --network perf4b-t -v "$S/r:/r:ro" -e HOST=p4r -e "Q=$2" -e VUS=32 -e "DUR=$3" \
  grafana/k6:2.3.0@sha256:2dd4756ec6e14e62778916e1eb850108e4b499304c02df56760fa0bdb0fba0b8 run -q /r/bench2.js 2>&1 | grep -E 'http_reqs|checks' | tr -s ' '
st=$(docker inspect p4r --format '{{.State.Status}} {{.State.ExitCode}}')
heap=$(docker logs p4r 2>&1 | grep -c 'zend_mm_heap')
echo "$1 q=$2 state=$st zend_mm_heap=$heap"
