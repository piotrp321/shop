#!/bin/sh
# P9: three pairs persistent/classic, cart writes N=32 for 60 s each: new Redis connections, Redis clients of the API,
# errors of the limiter in the log, TIME_WAIT towards Redis.
. "$(dirname "$0")/lib.sh"
for i in 1 2 3; do for V in persistent classic; do
  start $V; T0=$(date -u +%Y-%m-%dT%H:%M:%SZ); C0=$(rstat)
  r=$(k6run p9-$V-$i 60s); C1=$(rstat)
  tw=$(docker exec p4-api sh -c "awk '\$4==\"06\"{split(\$3,a,\":\"); print a[2]}' /proc/net/tcp /proc/net/tcp6" | grep -c 18EB || true)
  echo "$(ts) P9 $V run$i $r new_redis_conns=$((C1-C0)) api_redis_clients=$(rclients) tw_redis=$tw cache_warn=$(warns $T0 'Redis|rate limit|Cannot assign') $(state) heap=$(heap)"
done; done
docker rm -f p4-api >/dev/null
