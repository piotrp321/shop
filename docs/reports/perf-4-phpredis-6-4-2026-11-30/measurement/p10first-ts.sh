#!/bin/sh
# P10 return, first second: p10first.sh <fault refuse|drop|stop|pause> <seconds> <run>. Persistent mode, cart writes
# N=32 during the fault; right after the fault ends (no load in between) 31 cart creations from one new address:
# expect 30 x 201 then 429, i.e. the limiter counts on the first requests after the return.
. "$(dirname "$0")/lib.sh"
F=$1 D=$2 N=$3; L="p10first-$F-$N"
start persistent >/dev/null; k6run warm-$L 10s >/dev/null
case $F in
  refuse) ipt -I INPUT -p tcp --dport 6379 -j REJECT --reject-with tcp-reset ;;
  drop) ipt -I INPUT -p tcp --dport 6379 -j DROP ;;
  stop) docker stop $R >/dev/null ;;
  pause) docker pause $R >/dev/null ;;
esac
during=$(k6run $L ${D}s)
case $F in
  refuse) ipt -D INPUT -p tcp --dport 6379 -j REJECT --reject-with tcp-reset ;;
  drop) ipt -D INPUT -p tcp --dport 6379 -j DROP ;;
  stop) docker start $R >/dev/null; until docker exec $R redis-cli ping 2>/dev/null | grep -q PONG; do sleep 0.2; done ;;
  pause) docker unpause $R >/dev/null ;;
esac
T1=$(date -u +%Y-%m-%dT%H:%M:%S.%NZ 2>/dev/null || date -u +%Y-%m-%dT%H:%M:%SZ); echo "unpaused at $(python3 -c "import datetime;print(datetime.datetime.utcnow().isoformat())")"
t0=$(python3 -c 'import time; print(time.time())')
lim=$(limit429)
t1=$(python3 -c 'import time; print(time.time())')
echo "$(ts) $L during: $during | first after return: limit=$lim in $(python3 -c "print(round($t1-$t0,1))")s $(rages) api_established_to_redis=$(apiest) warn_after=$(warns $T1 'Failed|Redis') $(state) heap=$(heap)"
back=$(k6run back-$L 30s); echo "   then 30 s load: $back warn_since_return=$(warns $T1 'Failed|Redis')"
docker logs p4-api --since $T1 2>&1 | grep -E 'Failed|Redis' | grep -oE '"message":"[^"]{0,160}' | sort | uniq -c | head -5
echo "warning timestamps:"; docker logs -t p4-api  2>&1 | grep -E 'Redis connection failed' | cut -c1-30 | sort | sed -n '1p;$p'
echo "count by second:"; docker logs -t p4-api 2>&1 | grep -E 'Redis connection failed' | cut -c12-19 | sort | uniq -c | tail -8
