#!/bin/sh
# One thread: use, die, use at once, use after 4 s. Prints the answers and the Redis client ids.
set -u
S=$(cd "$(dirname "$0")/.." && pwd); E=$S/e992
docker rm -f p4s >/dev/null 2>&1
docker run -d --name p4s --network perf4b-t --cpuset-cpus 0-3 -v "$E/r4.php:/r/r4.php:ro" -v "$E/Caddyfile1:/etc/frankenphp/Caddyfile:ro" \
  "${IMG:-perf4b-api-prod:ca64acce}" frankenphp run --config /etc/frankenphp/Caddyfile >/dev/null
sleep 3
c() { docker run --rm --network perf4b-t curlimages/curl:8.18.0 -s -m 10 -o - -w ' [%{http_code}]\n' "http://p4s/r4.php?a=$1"; }
echo "use1: $(c use)"; echo "die: $(c die)"; echo "use2: $(c use)"; sleep 4; echo "use3: $(c use)"
echo "state=$(docker inspect p4s --format '{{.State.Status}}') log: $(docker logs p4s 2>&1 | grep -i -c 'maximum execution')"
docker rm -f p4s >/dev/null 2>&1
