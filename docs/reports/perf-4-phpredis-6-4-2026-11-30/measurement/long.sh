#!/bin/sh
# Long run: persistent, cart writes N=32 for 20 min; every 60 s memory of the container, Redis clients of the API and
# their ages (an age that keeps growing = no reconnection), total connections of Redis.
. "$(dirname "$0")/lib.sh"
start persistent; T0=$(date -u +%Y-%m-%dT%H:%M:%SZ); C0=$(rstat)
k6run long 20m > $P/out/long.res &
K=$!
for m in $(seq 1 20); do sleep 60
  mem=$(docker stats --no-stream --format '{{.MemUsage}}' p4-api)
  echo "$(ts) min=$m mem=$mem $(rages) redis_new_total=$(( $(rstat) - C0 ))"
done
wait $K; echo "$(ts) long $(cat $P/out/long.res) warn=$(warns $T0 'Redis|rate limit|Cannot assign') $(state) heap=$(heap)"
