#!/bin/sh
# The measurement of the criterion 3 of PERF-1 task 4 (docs/reports/runtime-config-baseline-2026-11-27.md, 9), on a stack with the data of the
# profile server. It runs from any directory:
#   STACK_DIR=<worktree of the stack> sh <this repository>/docs/reports/runtime-config-baseline-2026-11-27/task4-limits-run.sh <output directory>
# STACK_DIR (default: the current directory) is the worktree whose .env names the Compose project and the ports; the script reads only
# API_PORT, STORE_PORT and KEYCLOAK_PORT from it (no secret) and runs every `docker compose` there. The stack of the PERF-7 session is the project
# `perf-server` in .claude/worktrees/perf-server. The memory limits and the settings it runs with are those of that stack, and the script records
# them (containers-before.txt, threads.txt, ...): the measurement is valid for the limits of prod only if the stack has them.
#   LOGIN_EMAIL, LOGIN_PASSWORD   a customer of the realm shop for the session of the Redis test (default: the demo customer of e2e/support/accounts.ts)
#
# What it does: 16 of the heaviest API requests at once and 16 cold processings of imgproxy (memory of both every second, OOM kills of the
# project counted); then Redis: MEMORY USAGE of the keys of the sessions, the logins and the limiters, and with a small maxmemory what happens
# (no key lost, a write is an error, the API lets a request through, the store answers 503 to a new login and still reads a session that exists,
# rate-limit:check fails). It changes the maxmemory of Redis for a minute and puts it back.
set -u
O="$1"; mkdir -p "$O"
HERE="$(cd "$(dirname "$0")" && pwd)"
REPO="$(cd "$HERE/../../.." && pwd)"
STACK_DIR="${STACK_DIR:-$PWD}"
envval() { sed -n "s/^$1=//p" "$STACK_DIR/.env" | head -1; }
API="http://localhost:$(envval API_PORT)"; STORE="http://localhost:$(envval STORE_PORT)"
[ "$API" != "http://localhost:" ] && [ "$STORE" != "http://localhost:" ] || { echo "no API_PORT or STORE_PORT in $STACK_DIR/.env" >&2; exit 2; }
LOGIN_EMAIL="${LOGIN_EMAIL:-jan.kowalski@example.com}"; LOGIN_PASSWORD="${LOGIN_PASSWORD:-Klient-Demo-1}"
# Every command that reads the standard input of the script (a `while read` loop) must not be given it: docker compose exec -T would eat it.
dc() { (cd "$STACK_DIR" && docker compose "$@" < /dev/null); }
R() { dc exec -T redis redis-cli "$@"; }
stamp() { printf '%s %s\n' "$(date -u +%T)" "$1" >> "$O/phases.txt"; }
oom_kills() { for c in $(dc ps -q); do docker inspect -f '{{.Name}} limit={{.HostConfig.Memory}} oom={{.State.OOMKilled}} restarts={{.RestartCount}}' "$c"; done; }
(cd "$STACK_DIR" && sh "$HERE/sample.sh" "$O/samples.tsv" 5) & SAMPLER=$!
oom_kills > "$O/containers-before.txt"

# 0. What runs: the settings of task 4 as the containers see them.
dc exec -T api sh -c 'grep -n num_threads /etc/frankenphp/Caddyfile' > "$O/threads.txt" 2>&1
dc exec -T imgproxy sh -c 'echo IMGPROXY_WORKERS=$IMGPROXY_WORKERS' > "$O/imgproxy-workers.txt" 2>&1
dc exec -T varnish sh -c 'echo VARNISH_SIZE=$VARNISH_SIZE' > "$O/varnish-size.txt" 2>&1
{ R CONFIG GET maxmemory; R CONFIG GET maxmemory-policy; } > "$O/redis-config.txt" 2>&1
(cd "$REPO" && python3 load/baseline.py urls "$API" "$STORE" "$O/urls.json" --listings 400 --products 400 --seed 20261128) > "$O/urls.log" 2>&1

# 1. API: 16 parallel heaviest requests (16 different sitemap chunks), memory of the API sampled every second.
stamp "api16 start"
curl -s "$API/api/v1/sitemap/product-chunks" | python3 -c 'import json,sys; [print(c["key"]) for c in json.load(sys.stdin)["chunks"][:16]]' > "$O/chunks.txt"
api_id="$(dc ps -q api)"
( while :; do printf '%s ' "$(date +%s)"; docker exec "$api_id" sh -c 'grep -E "^(anon|file) " /sys/fs/cgroup/memory.stat | tr "\n" " "; cat /sys/fs/cgroup/memory.peak'; sleep 1; done > "$O/api16.mem" 2>&1 ) & APIMON=$!
while read -r k; do curl -s -o /dev/null -w '%{http_code} %{time_total} %{size_download}\n' "$API/api/v1/sitemap/products?chunk=$k" & done < "$O/chunks.txt" > "$O/api16.curl"
for p in $(jobs -p); do [ "$p" = "$APIMON" ] || [ "$p" = "$SAMPLER" ] || wait "$p"; done
sleep 3; kill $APIMON; stamp "api16 end"

# 2. imgproxy: 16 cold transforms (photo URLs of 16 products not requested before, the largest size).
stamp "img16 start"
python3 - "$API" > "$O/img16.urls" <<'PY'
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
img_id="$(dc ps -q imgproxy)"
( while :; do printf '%s ' "$(date +%s)"; docker exec "$img_id" sh -c 'grep -E "^(anon|file) " /sys/fs/cgroup/memory.stat | tr "\n" " "; cat /sys/fs/cgroup/memory.peak' 2>/dev/null || echo; sleep 1; done > "$O/img16.mem" 2>&1 ) & IMGMON=$!
while read -r u; do curl -s -o /dev/null -w '%{http_code} %{time_total} %{size_download}\n' "$u" & done < "$O/img16.urls" > "$O/img16.curl"
for p in $(jobs -p); do [ "$p" = "$IMGMON" ] || [ "$p" = "$SAMPLER" ] || wait "$p"; done
sleep 3; kill $IMGMON; stamp "img16 end"

# 3. Redis. First what the keys cost (D5 sizes maxmemory with it): a real login through the store (Keycloak form, cookie jar) makes a session,
# a login start makes a login transaction and its counter, a guest cart makes the keys of a limiter of the API.
stamp "redis start"
jar="$O/jar.txt"; : > "$jar"
action="$(curl -s -L -c "$jar" -b "$jar" "$STORE/auth/login" | sed -n 's/.*action="\([^"]*\)".*/\1/p' | head -1 | sed 's/&amp;/\&/g')"
if [ -n "$action" ]; then
  curl -s -o /dev/null -L -c "$jar" -b "$jar" --data-urlencode "username=$LOGIN_EMAIL" --data-urlencode "password=$LOGIN_PASSWORD" "$action"
fi
curl -s -o /dev/null -X POST "$API/api/v1/guest-carts" -H 'content-type: application/json' -d '{}'
curl -s -o /dev/null "$STORE/auth/login"
before="$(curl -s -b "$jar" "$STORE/auth/session")"
case "$before" in *'"email"'*) session=1 ;; *) session=0 ;; esac
{
  echo "--- the session before the test: $([ "$session" = 1 ] && echo "signed in (a real session of the store)" || echo "NOT signed in: the login through the Keycloak form failed, the check of the session below does not hold")"
  echo "--- MEMORY USAGE per prefix of key (bytes), count of the keys, TTL of one"
  R --scan | sed 's/:.*//' | sort | uniq -c | while read -r count prefix; do
    key="$(R --scan --pattern "$prefix:*" | head -1)"
    echo "$prefix count=$count usage=$(R MEMORY USAGE "$key") ttl=$(R TTL "$key")"
  done
  echo "--- used_memory before"; R INFO memory | grep -E '^used_memory:'
} > "$O/redis-usage.txt" 2>&1
original="$(R CONFIG GET maxmemory | tail -1)"; policy="$(R CONFIG GET maxmemory-policy | tail -1)"
used="$(R INFO memory | sed -n 's/^used_memory:\([0-9]*\).*/\1/p' | tr -d '\r')"
{ echo "original maxmemory=$original policy=$policy used=$used"; R CONFIG SET maxmemory "$((used + 3000000))"; R CONFIG SET maxmemory-policy noeviction; } > "$O/redis.txt" 2>&1
payload="$(head -c 100000 /dev/zero | tr '\0' x)"
i=0; while :; do out="$(R SET "filler:$i" "$payload" EX 3600)"; case "$out" in OK) i=$((i + 1)) ;; *) echo "filler $i: $out" >> "$O/redis.txt"; break ;; esac; [ "$i" -lt 200 ] || break; done
# The failed filler leaves a few bytes free, so a small write would still pass: maxmemory just below the memory used makes every write fail,
# as a Redis full of sessions would.
now="$(R INFO memory | sed -n 's/^used_memory:\([0-9]*\).*/\1/p' | tr -d '\r')"
{ echo "--- maxmemory below used_memory ($now)"; R CONFIG SET maxmemory "$((now - 500000))"; } >> "$O/redis.txt" 2>&1
{
  echo "--- no key lost: evicted_keys, the fillers written ($i), keys of the store still there"
  R INFO stats | grep -E 'evicted_keys'; R --scan --pattern 'session:*' | wc -l
  echo "--- a write is an error"
  R SET "task4-late" x
  echo "--- API (fail open: a request without the limit, a warning in the log)"
  curl -si -X POST "$API/api/v1/guest-carts" -H 'content-type: application/json' -d '{}' | head -1
  dc logs --since 2m api 2>&1 | grep -i -m3 'rate\|lock\|redis'
  echo "--- store: a new login is 503"
  curl -si "$STORE/auth/login" | head -1
  echo "--- store: the session that existed is read (a page of the signed in, not 503)"
  curl -s -o "$O/session-after.json" -w '%{http_code}\n' -b "$jar" "$STORE/auth/session"; grep -c '"email"' "$O/session-after.json"
  echo "--- rate-limit-check (the CronJob command) exits with an error"
  dc exec -T api bin/console rate-limit:check; echo "exit=$?"
} >> "$O/redis.txt" 2>&1
# Back to normal: the fillers out (inside the container: no loop reads the standard input of docker), the limit as it was, the check passes.
dc exec -T redis sh -c "redis-cli --scan --pattern 'filler:*' | while read -r k; do redis-cli DEL \"\$k\" > /dev/null; done"
{ R CONFIG SET maxmemory "$original"; R CONFIG SET maxmemory-policy "$policy"
  echo "--- after the cleaning"; R SET "task4-after" x; R DEL "task4-after"; dc exec -T api bin/console rate-limit:check; echo "exit=$?"; } >> "$O/redis.txt" 2>&1
stamp "redis end"

oom_kills > "$O/containers-after.txt"
dc exec -T api sh -c 'cat /sys/fs/cgroup/memory.events' > "$O/api-memory-events.txt" 2>&1
dc exec -T imgproxy sh -c 'cat /sys/fs/cgroup/memory.events' > "$O/imgproxy-memory-events.txt" 2>&1
kill $SAMPLER
stamp "done"
