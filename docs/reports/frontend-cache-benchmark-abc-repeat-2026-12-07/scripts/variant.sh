#!/bin/sh
# variant.sh <run R2|R3> <variant A|B|C>: the procedure of the A/B/C report for one variant, with load/ of fad9fa70:
# down without volumes, checkout, STORE_MODE=production make up (B: STORE_ISR_CACHE=off VARNISH_SIZE=512M, then redis-cache
# stopped), 90 s pause and the drained scheduled queue, warm-up 10 it/s 120 s, steady (cold) and steady-2 (warm) 25 it/s RSC 0.6
# 300 s, the ramp, the invalidation (steady 25 it/s 300 s with 40 writes/s from 60 s to 240 s).
r=$1; v=$2
S=/Users/pp/shop-load/cache-abc-repeat/scripts; L=/Users/pp/shop-load/cache-de/load; O=/Users/pp/shop-load/cache-abc-repeat/$r/$v
wt=/Users/pp/Development/claude/shop/.claude/worktrees/perf-server
M="sh $S/measure.sh $r/$v"
mkdir -p "$O"; cd "$wt" || exit 1
COMPOSE_PROFILES=replicas2,replicas4,checkout docker compose down > /dev/null 2>&1 || exit 1
case $v in A) c=8c2aa218 ;; *) c=f53ffad7 ;; esac
git checkout -q --detach $c || exit 1
unset STORE_ISR_CACHE VARNISH_SIZE
[ "$v" = B ] && export STORE_ISR_CACHE=off VARNISH_SIZE=512M
STORE_MODE=production make up > "$O/up.log" 2>&1 || { echo "up failed"; tail -20 "$O/up.log"; exit 1; }
[ "$v" = B ] && docker compose stop redis-cache > /dev/null 2>&1
{ git log --oneline -1; for k in STORE_MODE STORE_ISR_CACHE; do echo "store $k=$(docker compose exec -T store printenv $k | tr -d '\r')"; done
  echo "varnish VARNISH_SIZE=$(docker compose exec -T varnish printenv VARNISH_SIZE | tr -d '\r')"
  docker compose ps --format '{{.Service}} {{.Status}}' | grep -E '^(store|varnish|redis-cache) '; } > "$O/stack.txt"
[ "$(docker compose exec -T store printenv STORE_MODE | tr -d '\r\n')" = production ] || { echo "store not in production"; exit 1; }
sleep 90
i=0; while [ $i -lt 40 ]; do
  n=$(docker compose exec -T postgres psql -U postgres -d shop -Atc "select count(*) from messenger_messages where queue_name='scheduled' and available_at < now() and delivered_at is null")
  [ "$n" -lt 50 ] && break; i=$((i+1)); sleep 15
done
echo "scheduled due before the runs: $n" >> "$O/stack.txt"
$M warmup warmup.js -e WARMUP_RATE=10 -e WARMUP_SECONDS=120 -e WARMUP_CHECKOUTS=1 -e RSC_NAVIGATION_SHARE=0.6 > /dev/null 2>&1
$M steady steady.js -e STEADY_RATE=25 -e STEADY_SECONDS=300 -e CHECKOUT_VUS=1 -e RSC_NAVIGATION_SHARE=0.6 > /dev/null 2>&1
$M steady-2 steady.js -e STEADY_RATE=25 -e STEADY_SECONDS=300 -e CHECKOUT_VUS=1 -e RSC_NAVIGATION_SHARE=0.6 > /dev/null 2>&1
$M ramp saturate.js -e RAMP_START_RATE=10 -e RAMP_RATE_STEP=10 -e RAMP_STEP_SECONDS=30 -e RSC_NAVIGATION_SHARE=0.6 > /dev/null 2>&1
ADMIN_REFRESH_TOKEN=$(KEYCLOAK_PORT=8980 ADMIN_PORT=5973 python3 -I "$L/admin-token.py") || { echo "no token"; exit 1; }
export ADMIN_REFRESH_TOKEN
$M inval steady.js -e STEADY_RATE=25 -e STEADY_SECONDS=300 -e CHECKOUT_VUS=1 -e RSC_NAVIGATION_SHARE=0.6 > /dev/null 2>&1 & mp=$!
sleep 60
mkdir -p "$O/inval/writes"
WRITE_RATE=40 WRITE_SECONDS=180 WRITES_OUT="$O/inval/writes" sh $L/writes.sh > "$O/inval/writes/k6.txt" 2>&1
echo "writes exit $?" >> "$O/inval/writes/k6.txt"
wait $mp
for k in steady steady-2 ramp inval; do echo "== $k"; grep -E "page views|^\s+store |verdict|saturated" "$O/$k/summary.txt"; done
grep -E "^(verdict|freshness of the price)" "$O/inval/writes/k6.txt"
echo "VARIANT $r $v DONE"
