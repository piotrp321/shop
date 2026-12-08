#!/bin/sh
# measure.sh <variant A|B|C> <run name> <k6 script> [extra k6 args...]: one k6 run of load/ of f53ffad7 against the perf-server
# stack, with cgroup samples, Varnish and redis-cache counters before and after. Writes /Users/pp/shop-load/cache-abc/<variant>/<run>/.
set -u
v=$1; run=$2; script=$3; shift 3
S=/private/tmp/claude-501/s/426937647106/scratchpad/abc
wt=/Users/pp/Development/claude/shop/.claude/worktrees/perf-server
out=/Users/pp/shop-load/cache-abc/$v/$run; mkdir -p "$out"; rm -f "$out/stop"
cd "$wt"
. /Users/pp/Development/claude/shop/.claude/worktrees/k6-realistic-traffic/load/k6.sh
LOAD_DIR=/Users/pp/Development/claude/shop/.claude/worktrees/k6-realistic-traffic/load
network=$(docker inspect --format '{{range $n, $_ := .NetworkSettings.Networks}}{{$n}}{{end}}' "$(docker compose ps -q store)")
origin=$(docker compose exec -T store printenv STORE_URL | tr -d '\r\n')
case "$v" in A) store=http://store:3000 ;; *) store=http://varnish ;; esac
counters() {
  docker compose exec -T varnish varnishstat -1 -f MAIN.cache_hit -f MAIN.cache_miss -f MAIN.cache_hitpass -f MAIN.cache_hitmiss \
    -f MAIN.s_pass -f MAIN.client_req -f MAIN.n_object -f MAIN.n_purges -f MAIN.n_obj_purged -f SMA.s0.g_bytes -f MAIN.backend_req 2>/dev/null
  docker compose exec -T redis-cache sh -c 'REDISCLI_AUTH="$REDIS_CACHE_PASSWORD" redis-cli INFO stats; REDISCLI_AUTH="$REDIS_CACHE_PASSWORD" redis-cli INFO memory' 2>/dev/null |
    grep -E '^(keyspace_hits|keyspace_misses|evicted_keys|used_memory|used_memory_peak):' | tr -d '\r' | sed 's/^/redis /'
}
counters > "$out/counters0.txt"
sh $S/sample.sh "$out" & sp=$!
date +%s > "$out/t0"
k6_run "$network" "$out" "$script" -e STORE_URL=$store -e CHECKOUT_URL=http://store:3000 -e API_URL=http://api -e "STORE_ORIGIN=$origin" \
  -e POOL_FILE=/pool/pool.json -v /Users/pp/shop-load/cache-abc/pool:/pool:ro -e LOAD_SEED=1 "$@" > "$out/k6.txt" 2>&1
echo "k6 exit $?" >> "$out/k6.txt"
date +%s > "$out/t1"
touch "$out/stop"; wait $sp
counters > "$out/counters1.txt"
python3 -I $S/summ.py "$out"
