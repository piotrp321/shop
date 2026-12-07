#!/bin/sh
# prof.sh <name> <rate> <store url>: k6 steady.js (RSC 0.6, pool of 1M, LOAD_SEED=1) against the perf-server stack and a CPU profile
# (inspector, cdp-profile.mjs, 500 us sampling) of the next-server of the container `store` for PROF_SECONDS (default 90) from 60 s in.
# Writes /Users/pp/shop-load/cache-de/prof/<name>.cpuprofile and the k6 summary.
set -u
name=$1; rate=$2; target=$3; secs=${PROF_SECONDS:-90}
S=/Users/pp/shop-load/cache-de/scripts; out=/Users/pp/shop-load/cache-de/prof; mkdir -p "$out"
wt=/Users/pp/Development/claude/shop/.claude/worktrees/perf-server; cd "$wt" || exit 1
LOAD_DIR=/Users/pp/shop-load/cache-de/load; . $LOAD_DIR/k6.sh; LOAD_DIR=/Users/pp/shop-load/cache-de/load
network=$(docker inspect --format '{{range $n, $_ := .NetworkSettings.Networks}}{{$n}}{{end}}' "$(docker compose ps -q store)")
origin=$(docker compose exec -T store printenv STORE_URL | tr -d '\r\n')
( k6_run "$network" "$out" steady.js -e STORE_URL=$target -e CHECKOUT_URL=http://store:3000 -e API_URL=http://api -e "STORE_ORIGIN=$origin" \
    -e POOL_FILE=/pool/pool.json -v /Users/pp/shop-load/cache-abc/pool:/pool:ro -e LOAD_SEED=1 -e STEADY_RATE=$rate -e CHECKOUT_VUS=1 \
    -e RSC_NAVIGATION_SHARE=0.6 -e STEADY_SECONDS=$((secs + 90)) > "$out/k6-$name.txt" 2>&1; echo "k6 exit $?" >> "$out/k6-$name.txt" ) &
k6pid=$!
sleep 60
pid=$(docker compose exec -T store sh -c "ps -o pid,args | grep next-server | grep -v grep | awk '{print \$1}'" | tr -d '\r\n')
docker compose exec -T store kill -USR1 "$pid"; sleep 2
docker compose cp $S/cdp-profile.mjs store:/tmp/cdp-profile.mjs
c0=$(docker compose exec -T store awk '/^usage_usec/{print $2}' /sys/fs/cgroup/cpu.stat | tr -d '\r')
docker compose exec -T store node /tmp/cdp-profile.mjs $secs /tmp/$name.cpuprofile
c1=$(docker compose exec -T store awk '/^usage_usec/{print $2}' /sys/fs/cgroup/cpu.stat | tr -d '\r')
docker compose cp store:/tmp/$name.cpuprofile "$out/$name.cpuprofile"
echo "store cgroup CPU during the profile: $(( (c1 - c0) / 1000 / secs )) ms per s" | tee "$out/$name-cpu.txt"
wait $k6pid
grep -E "^\s+(read|rsc|product|category|search|home) |verdict" "$out/k6-$name.txt"
