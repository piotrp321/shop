#!/bin/sh
# runs.sh <variant dir> <kind...>: the runs of the A/B/C report for one stack (D1, E1, D2, D4...), k6 always to http://varnish.
#   warm   warm-up 120 s at 10 it/s, RSC 0.6
#   steady steady 25 it/s for 300 s, RSC 0.6
#   ramp   saturate.js from 10 it/s, +10 every 30 s, RSC 0.6
#   inval  steady 25 it/s for 300 s with 40 writes/s from 60 s to 240 s, then replica-check.js on every replica
#   soak   steady 25 it/s for SOAK_SECONDS (default 2400) with 40 writes/s for all but the last 60 s
v=$1; shift
S=/Users/pp/shop-load/cache-de/scripts; M=$S/measure.sh; L=/Users/pp/shop-load/cache-de/load
wt=/Users/pp/Development/claude/shop/.claude/worktrees/perf-server
cd "$wt" || exit 1
[ "$(docker compose exec -T store printenv STORE_MODE | tr -d '\r\n')" = production ] || { echo "store is not in production mode"; exit 1; }
token() { ADMIN_REFRESH_TOKEN=$(KEYCLOAK_PORT=8980 ADMIN_PORT=5973 python3 -I "$L/admin-token.py") || { echo "no token"; exit 1; }; export ADMIN_REFRESH_TOKEN; }
replicas=$(docker compose exec -T api printenv STORE_INTERNAL_URL | tr -d '\r\n')
check() {
  out=$1; token
  slugs=$(python3 -I -c "import json,random; d=json.load(open('/Users/pp/shop-load/cache-abc/pool/pool.json')); random.seed(7); print(','.join(random.sample(d['slugs'], 6)))")
  ( LOAD_DIR=$L; . $L/k6.sh; LOAD_DIR=$L
    network=$(docker inspect --format '{{range $n, $_ := .NetworkSettings.Networks}}{{$n}}{{end}}' "$(docker compose ps -q store)")
    k6_run "$network" "" replica-check.js -e "REPLICAS=$replicas" -e VARNISH=http://varnish -e "SLUGS=$slugs" -e API_URL=http://api \
      -e KEYCLOAK_URL=http://keycloak:8080 -e ADMIN_REFRESH_TOKEN ) > "$out/replica-check.txt" 2>&1
  grep -v "^time=" "$out/replica-check.txt" | tail -12
}
writes() { # <out> <seconds>
  mkdir -p "$1/writes"
  WRITE_RATE=40 WRITE_SECONDS=$2 WRITES_OUT="$1/writes" sh $L/writes.sh > "$1/writes/k6.txt" 2>&1
  echo "writes exit $?" >> "$1/writes/k6.txt"
}
for k in "$@"; do
  case $k in
  warm) sh $M $v warmup warmup.js -e WARMUP_RATE=10 -e WARMUP_SECONDS=120 -e WARMUP_CHECKOUTS=1 -e RSC_NAVIGATION_SHARE=0.6 > /dev/null ;;
  steady10*) sh $M $v $k steady.js -e STEADY_RATE=10 -e STEADY_SECONDS=300 -e CHECKOUT_VUS=1 -e RSC_NAVIGATION_SHARE=0.6 ;;
  restart) docker compose restart store > /dev/null 2>&1; i=0; until docker compose ps store | grep -q healthy || [ $i -gt 40 ]; do sleep 5; i=$((i+1)); done
    docker compose restart varnish > /dev/null 2>&1; sleep 10 ;;
  steady*) sh $M $v $k steady.js -e STEADY_RATE=25 -e STEADY_SECONDS=300 -e CHECKOUT_VUS=1 -e RSC_NAVIGATION_SHARE=0.6 ;;
  ramp) sh $M $v ramp saturate.js -e RAMP_START_RATE=10 -e RAMP_RATE_STEP=10 -e RAMP_STEP_SECONDS=30 -e RSC_NAVIGATION_SHARE=0.6 ;;
  inval)
    token; out=/Users/pp/shop-load/cache-de/$v/inval
    sh $M $v inval steady.js -e STEADY_RATE=${INVAL_RATE:-25} -e STEADY_SECONDS=300 -e CHECKOUT_VUS=1 -e RSC_NAVIGATION_SHARE=0.6 & mp=$!
    sleep 60; writes $out 180; wait $mp
    grep -E "verdict|freshness|dropped|exit" "$out/writes/k6.txt" | head -20
    check $out ;;
  soak)
    token; s=${SOAK_SECONDS:-2400}; out=/Users/pp/shop-load/cache-de/$v/soak
    sh $M $v soak steady.js -e STEADY_RATE=${INVAL_RATE:-25} -e STEADY_SECONDS=$s -e CHECKOUT_VUS=1 -e RSC_NAVIGATION_SHARE=0.6 & mp=$!
    sleep 30; writes $out $((s - 90)); wait $mp
    grep -E "verdict|freshness|dropped|exit" "$out/writes/k6.txt" | head -20
    check $out ;;
  esac
done
echo "RUNS $v DONE"
