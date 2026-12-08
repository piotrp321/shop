#!/bin/sh
# measure.sh <out dir under cache-abc-repeat, e.g. R2/B> <run name> <k6 script> [extra k6 args...]: one k6 run of load/ of fad9fa70 against the perf-server
# stack (k6 to http://store:3000 for A, http://varnish for B and C), with cgroup and process samples, Varnish counters before and after, and the Varnish logs of
# the run: backend.log (each fetch from a store replica: x-nextjs-cache of the answer, the RSC header, the URL, the status, the
# backend) and client.log (each request of a client: hit/miss of Varnish, RSC, URL, status). Writes /Users/pp/shop-load/cache-abc-repeat/<out dir>/<run>/.
set -u
v=$1; run=$2; script=$3; shift 3
S=/Users/pp/shop-load/cache-abc-repeat/scripts
wt=/Users/pp/Development/claude/shop/.claude/worktrees/perf-server
out=/Users/pp/shop-load/cache-abc-repeat/$v/$run; mkdir -p "$out"; rm -f "$out/stop"
cd "$wt"
LOAD_DIR=/Users/pp/shop-load/cache-de/load
. $LOAD_DIR/k6.sh
LOAD_DIR=/Users/pp/shop-load/cache-de/load
network=$(docker inspect --format '{{range $n, $_ := .NetworkSettings.Networks}}{{$n}}{{end}}' "$(docker compose ps -q store)")
origin=$(docker compose exec -T store printenv STORE_URL | tr -d '\r\n')
counters() {
  docker compose exec -T varnish varnishstat -1 -f MAIN.cache_hit -f MAIN.cache_miss -f MAIN.cache_hitpass -f MAIN.cache_hitmiss \
    -f MAIN.s_pass -f MAIN.client_req -f MAIN.n_object -f MAIN.n_purges -f MAIN.n_obj_purged -f SMA.s0.g_bytes -f MAIN.backend_req 2>/dev/null
  docker compose exec -T redis-cache sh -c 'REDISCLI_AUTH="$REDIS_CACHE_PASSWORD" redis-cli INFO stats; REDISCLI_AUTH="$REDIS_CACHE_PASSWORD" redis-cli INFO memory' 2>/dev/null |
    grep -E '^(keyspace_hits|keyspace_misses|evicted_keys|used_memory|used_memory_peak):' | tr -d '\r' | sed 's/^/redis /'
}
ncsa() {
  docker compose exec -T varnish sh -c 'rm -f /tmp/ncsa-*;
    varnishncsa -b -D -P /tmp/ncsa-b.pid -w /tmp/ncsa-b.log -F "%{x-nextjs-cache}o|%{RSC}i|%U%q|%s|%{VSL:BackendOpen[2]}x";
    varnishncsa -c -D -P /tmp/ncsa-c.pid -w /tmp/ncsa-c.log -F "%{Varnish:hitmiss}x|%{RSC}i|%U%q|%s|%{Varnish:handling}x"'
}
ncsa_stop() {
  docker compose exec -T varnish sh -c 'kill $(cat /tmp/ncsa-b.pid) $(cat /tmp/ncsa-c.pid)'
  docker compose exec -T varnish cat /tmp/ncsa-b.log > "$out/backend.log"
  docker compose exec -T varnish cat /tmp/ncsa-c.log > "$out/client.log"
}
counters > "$out/counters0.txt"
ncsa
sh $S/sample.sh "$out" & sp=$!
date +%s > "$out/t0"
case "$v" in */A) store=http://store:3000 ;; *) store=http://varnish ;; esac
k6_run "$network" "$out" "$script" -e STORE_URL=$store -e CHECKOUT_URL=http://store:3000 -e API_URL=http://api -e "STORE_ORIGIN=$origin" \
  -e POOL_FILE=/pool/pool.json -v /Users/pp/shop-load/cache-abc/pool:/pool:ro -e LOAD_SEED=1 "$@" > "$out/k6.txt" 2>&1
echo "k6 exit $?" >> "$out/k6.txt"
date +%s > "$out/t1"
touch "$out/stop"; wait $sp
ncsa_stop
counters > "$out/counters1.txt"
python3 -I $S/summ.py "$out" | tee "$out/summary.txt"
