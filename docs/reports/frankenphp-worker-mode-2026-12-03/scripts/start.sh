#!/bin/sh
# start.sh <mode> [extra docker args]: one prod API container fpw-api in the network of the stack fpworker. Waits for /health.
set -eu
SP=$(cd "$(dirname "$0")" && pwd); M=$1; shift
docker rm -f fpw-api >/dev/null 2>&1 || true
docker run -d --name fpw-api --network fpworker_default -m 2g --memory-swap 2g --env-file "$SP/api.env" -e API_PHP_MODE=$M "$@" ${IMG:-fpw-api:worker} >/dev/null
for i in $(seq 1 60); do
  c=$(docker run --rm --network fpworker_default curlimages/curl:8.11.1 -s -o /dev/null -w '%{http_code}' http://fpw-api/health 2>/dev/null || true)
  [ "$c" = 200 ] && { echo "fpw-api $M ready"; exit 0; }; sleep 1
done
echo "fpw-api $M not ready ($c)" >&2; docker logs fpw-api 2>&1 | tail -20 >&2; exit 1
