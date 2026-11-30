#!/bin/sh
# Before (main a29e291f, phpredis 6.3.0, lazy non-persistent connections) vs after (branch, classic): cart writes N=32
# while the Redis of the rate limiters is unavailable. 2 runs per mode and fault, alternating.
P=$(cd "$(dirname "$0")" && pwd)
for n in 1 2; do for f in pause drop refuse; do for m in main classic; do $P/p10.sh $m $f 60 $n; done; done; done
docker rm -f p4-api >/dev/null
