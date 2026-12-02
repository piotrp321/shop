#!/bin/sh
# Every P10 Redis run, persistent and classic alternating per scenario.
P=$(cd "$(dirname "$0")" && pwd)
for n in 1 2 3; do for m in persistent classic; do $P/p10.sh $m refuse 120 $n; done; done
for m in persistent classic; do $P/p10.sh $m stop 180 1; done
for m in persistent classic; do $P/p10.sh $m pause 300 1; done
for n in 1 2 3; do for m in persistent classic; do $P/p10.sh $m drop 600 $n; done; done
docker rm -f p4-api >/dev/null
