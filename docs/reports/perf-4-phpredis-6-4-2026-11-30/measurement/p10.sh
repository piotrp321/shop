#!/bin/sh
# P10 for Redis: p10.sh <mode> <fault> <seconds> <run>. Fault: refuse (iptables REJECT tcp-reset), stop (docker stop),
# drop (iptables DROP), pause (docker pause). Cart writes N=32 during the fault, then the return: 30 s of load, the
# Redis clients of the API (count, ages), new Redis connections during the return, 30 creations + 429, codes, state.
. "$(dirname "$0")/lib.sh"
M=$1 F=$2 D=$3 N=$4; L="p10-$M-$F-$N"
start $M >/dev/null; k6run warm-$L 10s >/dev/null
T0=$(date -u +%Y-%m-%dT%H:%M:%SZ)
case $F in
  refuse) ipt -I INPUT -p tcp --dport 6379 -j REJECT --reject-with tcp-reset ;;
  drop) ipt -I INPUT -p tcp --dport 6379 -j DROP ;;
  stop) docker stop $R >/dev/null ;;
  pause) docker pause $R >/dev/null ;;
esac
during=$(k6run $L ${D}s)
health=$(docker run --rm --network $NET $CURL -s -m 5 -o /dev/null -w '%{http_code}' http://p4-api/health)
case $F in
  refuse|drop) ipt -D INPUT -p tcp --dport 6379 -j $( [ $F = refuse ] && echo "REJECT --reject-with tcp-reset" || echo DROP ) ;;
  stop) docker start $R >/dev/null; until docker exec $R redis-cli ping 2>/dev/null | grep -q PONG; do sleep 0.2; done ;;
  pause) docker unpause $R >/dev/null ;;
esac
T1=$(date -u +%Y-%m-%dT%H:%M:%SZ)
failed=$(warns $T0 'Failed to take the lock|Failed to fetch|Failed to save|Failed to release|Redis')
errno=$(docker logs p4-api --since $T0 2>&1 | grep -m1 -oE '(No connection to the Redis[^"]{0,120}|Connection (refused|timed out)|php_network_getaddresses[^"]{0,60}|read error on connection[^"]{0,40}|Operation timed out)' | head -1)
C0=$(rstat); back=$(k6run back-$L 30s); C1=$(rstat)
echo "$(ts) $L during: $during health=$health failed_redis_ops_logged=$failed errno='$errno' | return: $back new_conns_30s=$((C1-C0)) $(rages) api_established_to_redis=$(apiest) limit=$(limit429) warn_after=$(warns $T1 'Failed|Redis') $(state) heap=$(heap)"
