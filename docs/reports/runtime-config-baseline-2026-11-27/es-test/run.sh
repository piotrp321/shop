#!/bin/sh
# Usage: run.sh NAME MEM HEAP [full]  — one variant: switch ES, warm-up with other addresses, then the same measured
# addresses for every variant (API directly, no Varnish). Raw results in $D/NAME/.
set -u
NAME=$1; MEM=$2; HEAP=$3; FULL=${4:-}; D=$(cd "$(dirname "$0")" && pwd); O=$D/$NAME; mkdir -p "$O"
L="docker exec perf1-loader python3 /m/baseline.py"; K=home,home_deep,department,department_deep,leaf,leaf_filter,phrase,phrase_deep,phrase_filter
"$D/variant.sh" "$MEM" "$HEAP" > "$O/variant.txt" 2>&1 || { cat "$O/variant.txt"; exit 1; }
"$D/sampler.sh" "$O/samples.raw" & SP=$!
mark() { echo "$1 $(date -u +%H:%M:%S)" >> "$O/phases.txt"; docker stats --no-stream --format "{{.Name}} {{.CPUPerc}}" | sort -k2 -rn | head -4 | sed "s/^/  $1 /" >> "$O/host.txt"; }
mark warmup; $L run /u/warm-urls.json /o/$NAME/warm.jsonl --mode burst --n 30 --rounds 16 --pause 3 --kinds $K --target api > "$O/warm.txt" 2>&1
mark single; $L run /u/meas-urls.json /o/$NAME/single.jsonl --mode single --kinds $K --target api > "$O/single.txt" 2>&1
mark open16; $L run /u/open-urls.json /o/$NAME/open16.jsonl --mode open --rate 16 --duration 60 --kinds leaf,leaf_filter --target api > "$O/open16.txt" 2>&1
mark burst; $L run /u/burst-urls.json /o/$NAME/burst.jsonl --mode burst --n 100 --rounds 3 --pause 60 --kinds $K --target api > "$O/burst.txt" 2>&1
if [ "$FULL" = full ]; then
  mark burst2; $L run /u/burst2-urls.json /o/$NAME/burst2.jsonl --mode burst --n 100 --rounds 3 --pause 60 --kinds $K --target api > "$O/burst2.txt" 2>&1
fi
mark end; sleep 6; kill $SP
docker logs --since "$(head -1 "$O/phases.txt" | awk '{print $2}')" perf-server-elasticsearch-1 2>&1 | grep -E "G1GC|CircuitBreaking|rejected|OutOfMemory" > "$O/es-log.txt" || true
echo "done $NAME"
