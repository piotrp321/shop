#!/bin/sh
# P11 on FrankenPHP (prod image of the branch, persistent PDO, one PHP thread, max_execution_time 1 s, read timeout of
# the limiters 5 s): a cart creation dies with a fatal error while the lock call of its limiter waits for a paused
# Redis; after Redis resumes, the next requests of the same thread must count exactly (30 x 201, then 429).
. "$(dirname "$0")/lib.sh"
docker rm -f p4-api >/dev/null 2>&1 || true
docker run -d --name p4-api --network $NET --cpuset-cpus 0-7 -m 2g --env-file "$S/api.env" -v "$P/p11/Caddyfile.p11:/etc/frankenphp/Caddyfile:ro" n992-p11 >/dev/null
for i in $(seq 1 60); do c=$(docker run --rm --network $NET $CURL -s -o /dev/null -w '%{http_code}' http://p4-api/health 2>/dev/null || true); [ "$c" = 200 ] && break; sleep 1; done
post() { docker run --rm --network $NET $CURL -s -m 15 -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' -H "CF-Connecting-IP: $1" -d '{}' http://p4-api/api/v1/guest-carts; }
ids() { ip=$(apiip); docker exec $R redis-cli client list | grep "addr=$ip:" | sed -E 's/^id=([0-9]+) addr=[^ ]+ .* age=([0-9]+).*/id=\1 age=\2/' | tr '\n' ' '; }
echo "$(ts) warm: $(post 10.251.0.1) redis: $(ids)"
for r in 1 2 3; do
  T0=$(date -u +%Y-%m-%dT%H:%M:%SZ)
  if [ "${MODE:-pause}" = pause ]; then docker pause $R >/dev/null; else docker exec $R redis-cli client pause 4000 write >/dev/null; fi
  code=$(post 10.251.$r.2)
  if [ "${MODE:-pause}" = pause ]; then sleep 1; docker unpause $R >/dev/null; else docker exec $R redis-cli client unpause >/dev/null; fi; sleep 1
  fatal=$(docker logs p4-api --since $T0 2>&1 | grep -c 'Maximum execution time' || true)
  echo "$(ts) round $r: killed request -> $code, fatal_in_log=$fatal, redis after: $(ids)"
  echo "$(ts) round $r: next 31 creations from one address (same thread): $(limit429)  redis: $(ids)  warnings=$(warns $T0 'Redis|rate limit') $(state) heap=$(heap)"
done
docker logs p4-api 2>&1 | grep -m1 'Maximum execution time' | cut -c1-600
docker rm -f p4-api >/dev/null
