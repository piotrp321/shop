#!/bin/sh
# inval.sh <variant>: steady reads at 25 it/s (RSC 0.6) for 300 s, with 40 writes/s (prices, stock receipts) from 60 s to 240 s.
v=$1; S=/private/tmp/claude-501/s/426937647106/scratchpad/abc
wt=/Users/pp/Development/claude/shop/.claude/worktrees/perf-server
n=${INVAL_NAME:-inval}; out=/Users/pp/shop-load/cache-abc/$v/$n; mkdir -p "$out/writes"
cd "$wt"
ADMIN_REFRESH_TOKEN=$(python3 -I "$wt/load/admin-token.py") || { echo "no token"; exit 1; }
export ADMIN_REFRESH_TOKEN
sh $S/measure.sh $v $n steady.js -e STEADY_RATE=25 -e STEADY_SECONDS=300 -e CHECKOUT_VUS=1 -e RSC_NAVIGATION_SHARE=0.6 &
mp=$!
sleep 60
WRITE_RATE=40 WRITE_SECONDS=180 WRITES_OUT="$out/writes" sh /Users/pp/Development/claude/shop/.claude/worktrees/k6-realistic-traffic/load/writes.sh > "$out/writes/k6.txt" 2>&1
echo "writes exit $?" >> "$out/writes/k6.txt"
wait $mp
grep -E "verdict|freshness|writes|dropped|p95|exit" "$out/writes/k6.txt" | head -30
echo INVAL DONE
