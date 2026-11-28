#!/bin/sh
# Usage, from the repository root on the perf1 stack with the limits of task 4 (docs/reports/runtime-config-baseline-2026-11-27.md, 9):
#   sh docs/reports/runtime-config-baseline-2026-11-27/task4-limits-run.sh <output directory>
# The criterion 3 of the task: 16 of the heaviest API requests at once and 16 cold processings of imgproxy (the steps 3 and 4 of
# concurrent-run.sh with the limits of prod: API 2g, imgproxy 512m with IMGPROXY_WORKERS 4), the memory of both sampled every second and the
# OOM kills of the project counted; then Redis with a small maxmemory (what answers, what is lost).
set -u
O="$1"; mkdir -p "$O"
API=http://localhost:48502; STORE=http://localhost:48500
stamp() { printf '%s %s\n' "$(date -u +%T)" "$1" >> "$O/phases.txt"; }
R() { docker compose exec -T redis redis-cli "$@"; }
oom_kills() { for c in $(docker compose ps -q); do printf '%s ' "$(docker inspect -f '{{.Name}} oom={{.State.OOMKilled}} restarts={{.RestartCount}}' "$c")"; echo; done; }
sh docs/reports/runtime-config-baseline-2026-11-27/sample.sh "$O/samples.tsv" 5 & SAMPLER=$!
oom_kills > "$O/containers-before.txt"

# 0. What runs: the settings of task 4 as the containers see them.
docker compose exec -T api sh -c 'grep -c . /etc/frankenphp/Caddyfile >/dev/null && grep -n num_threads /etc/frankenphp/Caddyfile' > "$O/threads.txt" 2>&1
docker compose exec -T imgproxy sh -c 'echo IMGPROXY_WORKERS=$IMGPROXY_WORKERS' > "$O/imgproxy-workers.txt" 2>&1
docker compose exec -T varnish sh -c 'echo VARNISH_SIZE=$VARNISH_SIZE' > "$O/varnish-size.txt" 2>&1
R CONFIG GET maxmemory > "$O/redis-config.txt"; R CONFIG GET maxmemory-policy >> "$O/redis-config.txt"
python3 load/baseline.py urls "$API" "$STORE" "$O/urls.json" --listings 400 --products 400 --seed 20261128 > "$O/urls.log" 2>&1

# 1. API: 16 parallel heaviest requests (16 different sitemap chunks), memory of the API sampled every second.
stamp "api16 start"
curl -s "$API/api/v1/sitemap/product-chunks" | python3 -c 'import json,sys; [print(c["key"]) for c in json.load(sys.stdin)["chunks"][:16]]' > "$O/chunks.txt"
( while :; do printf '%s ' "$(date +%s)"; docker exec "$(docker compose ps -q api)" sh -c 'grep -E "^(anon|file) " /sys/fs/cgroup/memory.stat | tr "\n" " "; cat /sys/fs/cgroup/memory.peak'; sleep 1; done > "$O/api16.mem" 2>&1 ) & APIMON=$!
while read -r k; do curl -s -o /dev/null -w '%{http_code} %{time_total} %{size_download}\n' "$API/api/v1/sitemap/products?chunk=$k" & done < "$O/chunks.txt" > "$O/api16.curl"
for p in $(jobs -p); do [ "$p" = "$APIMON" ] || [ "$p" = "$SAMPLER" ] || wait "$p"; done
sleep 3; kill $APIMON; stamp "api16 end"

# 2. imgproxy: 16 cold transforms (photo URLs of 16 products not requested before, the largest size).
stamp "img16 start"
python3 - "$API" "$O/urls.json" > "$O/img16.urls" <<'PY'
import json, sys, urllib.request
api = sys.argv[1]
chunks = json.load(urllib.request.urlopen(api + "/api/v1/sitemap/product-chunks"))["chunks"]
out, originals = [], set()
for c in chunks[-3:]:
    for p in json.load(urllib.request.urlopen(api + "/api/v1/sitemap/products?chunk=" + c["key"]))["items"][:60]:
        d = json.load(urllib.request.urlopen(api + "/api/v1/products/" + p["slug"]))
        for img in (d.get("zoomImages") or []) + (d.get("images") or []):
            webp = (img.get("variants") or {}).get("webp") or []
            if not webp: continue
            best = max(webp, key=lambda v: v["width"])["url"]
            origin = best.rsplit("/", 1)[-1]
            if origin not in originals:
                originals.add(origin); out.append(best)
            break
        if len(out) >= 16: break
    if len(out) >= 16: break
print("\n".join(out))
PY
( while :; do printf '%s ' "$(date +%s)"; docker exec "$(docker compose ps -q imgproxy)" sh -c 'grep -E "^(anon|file) " /sys/fs/cgroup/memory.stat | tr "\n" " "; cat /sys/fs/cgroup/memory.peak' 2>/dev/null || echo; sleep 1; done > "$O/img16.mem" 2>&1 ) & IMGMON=$!
while read -r u; do curl -s -o /dev/null -w '%{http_code} %{time_total} %{size_download}\n' "$u" & done < "$O/img16.urls" > "$O/img16.curl"
for p in $(jobs -p); do [ "$p" = "$IMGMON" ] || [ "$p" = "$SAMPLER" ] || wait "$p"; done
sleep 3; kill $IMGMON; stamp "img16 end"

# 3. Redis with a small maxmemory: fill it, then look at the five behaviors of the criterion (spec, "Redis").
stamp "redis start"
R SET "session:task4-existing" "an existing session" EX 3600 > "$O/redis.txt"
R CONFIG SET maxmemory 3mb >> "$O/redis.txt"
R CONFIG SET maxmemory-policy noeviction >> "$O/redis.txt"
payload="$(head -c 100000 /dev/zero | tr '\0' x)"
i=0; while :; do out="$(R SET "filler:$i" "$payload" EX 3600)"; case "$out" in OK) i=$((i + 1)) ;; *) echo "filler $i: $out" >> "$O/redis.txt"; break ;; esac; [ "$i" -lt 200 ] || break; done
{
  echo "--- no key lost: the existing session, the fillers written, evicted_keys"
  R GET "session:task4-existing"; R DBSIZE; R INFO stats | grep -E 'evicted_keys'
  echo "--- a write is an error"
  R SET "task4-late" x
  echo "--- API (fail open: a request without the limit, a warning in the log)"
  curl -si -X POST "$API/api/v1/guest-carts" -H 'content-type: application/json' -d '{}' | head -1
  docker compose logs --since 2m api 2>&1 | grep -i -m3 'rate\|lock\|redis'
  echo "--- store: a new login is 503, an existing session is read"
  curl -si "$STORE/auth/login" | head -1
  echo "--- rate-limit-check (the CronJob command) exits with an error"
  docker compose exec -T api bin/console rate-limit:check; echo "exit=$?"
} >> "$O/redis.txt" 2>&1
# Back to normal: the fillers out, the limit as in compose, the check passes.
R --scan --pattern 'filler:*' | while read -r k; do R DEL "$k" > /dev/null; done
R CONFIG SET maxmemory 128mb >> "$O/redis.txt"
{ echo "--- after the cleaning"; R SET "task4-after" x; R DEL "task4-after" "session:task4-existing"; docker compose exec -T api bin/console rate-limit:check; echo "exit=$?"; } >> "$O/redis.txt" 2>&1
stamp "redis end"

oom_kills > "$O/containers-after.txt"
docker compose exec -T api sh -c 'for f in /sys/fs/cgroup/memory.events; do cat $f; done' > "$O/api-memory-events.txt" 2>&1
docker compose exec -T imgproxy sh -c 'cat /sys/fs/cgroup/memory.events' > "$O/imgproxy-memory-events.txt" 2>&1
kill $SAMPLER
stamp "done"
