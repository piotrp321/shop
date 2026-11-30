#!/bin/sh
# window3.sh: reproduction of the zend_mm_heap crash (report §6.2).
# A: r2.php (Symfony RedisAdapter/Lock path) on the private stack perf4b-t, Redis refused, 90 s each.
# B: worker mode with a refused Redis (REDIS_HOST=postgres) on perf-server, cart writes N=32, 180 s x 2.
set -u
S=$(cd "$(dirname "$0")/.." && pwd); O=$S/b/out/window3.txt
echo "== window3 $(TZ=Europe/Warsaw date +%H:%M)" >> "$O"
for c in "sym-both-persistent pdo=persistent&m=both" "sym-both-persistent pdo=persistent&m=both" \
         "sym-raw-persistent pdo=persistent&m=raw" "sym-both-plain pdo=plain&m=both"; do
  set -- $c; "$S/r/run2.sh" "$1" "$2" 90s >> "$O" 2>&1
done
docker rm -f p4r >/dev/null 2>&1
for i in 1 2; do
  EXTRA="-e REDIS_HOST=postgres" "$S/b/start.sh" worker >> "$O" 2>&1 || { echo "worker start failed" >> "$O"; continue; }
  "$S/b/run.sh" worker-refused-$i cart_write 32 180s >> "$O" 2>&1
  echo "worker-refused-$i state=$(docker inspect p4-api --format '{{.State.Status}} {{.State.ExitCode}} restarts={{.RestartCount}}') zend_mm_heap=$(docker logs p4-api 2>&1 | grep -c zend_mm_heap) redis_errors=$(docker logs p4-api 2>&1 | grep -c -E 'RedisException|Connection refused')" >> "$O"
done
docker rm -f p4-api >/dev/null 2>&1
echo "== end $(TZ=Europe/Warsaw date +%H:%M)" >> "$O"
