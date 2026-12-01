#!/bin/sh
# make load-overload-check: the tools of the overload runs and of the rollout probe of PERF-3 (load/overload.sh,
# overload_report.py, deploy_probe.py) on the paths of failure and on what needs no stack: a wrong fault, no SHOP_URLS, a fault
# that outlasts the run, no stack; the report on points and events written by hand (the 5 s buckets, the figures of the fault,
# a missing or empty file); the probe against a local server whose page names one file that is missing for a while (the window,
# the pages after the upgrade, a broken log). Needs python3 and docker (only for "no stack"). Exit code: 0 when every case
# passes, 1 when one fails.
set -u

here="$(cd "$(dirname "$0")" && pwd)"
load="$(cd "$here/.." && pwd)"
cd "$load/.." || exit 2
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
failed=0

# expect <name> <expected exit code> <text the output must contain> -- <command...>
expect() {
  name="$1" want="$2" text="$3"
  shift 4
  output="$("$@" 2>&1)"
  code=$?
  if [ "$code" -eq "$want" ] && printf '%s' "$output" | grep -qF -- "$text"; then
    echo "ok   $name (exit $code)"
  else
    echo "FAIL $name: exit $code (wanted $want), wanted '$text' in: $(printf '%s' "$output" | tail -n 3 | tr '\n' ' ')"
    failed=1
  fi
}

echo '{"entries": []}' > "$work/urls.json"
expect "wrong fault" 2 "the fault is none" -- sh "$load/overload.sh" nonsense "$work/out"
expect "no SHOP_URLS" 2 "SHOP_URLS must be" -- env -u SHOP_URLS sh "$load/overload.sh" none "$work/out"
expect "fault outlasts the run" 2 "must end before the run" -- env SHOP_URLS="$work/urls.json" FAULT_AT=100 FAULT_SECONDS=90 sh "$load/overload.sh" es-pause "$work/out"
expect "seconds not a number" 2 "whole seconds" -- env SHOP_URLS="$work/urls.json" FAULT_AT=1.5 sh "$load/overload.sh" es-pause "$work/out"
expect "no stack" 2 "is not running" -- env SHOP_URLS="$work/urls.json" COMPOSE_PROJECT_NAME=load-overload-check-no-such-stack sh "$load/overload.sh" none "$work/out"

# Points written by hand: a run from 1000 s, the fault from 1010 to 1020 s. Listings: full before, a refusal at once and one
# that waited 5 s during the fault, degraded until 1024 s after it. Carts fast, one order at 900 ms during the fault.
python3 -I - "$work" << 'EOF'
import json, sys
from datetime import datetime, timezone
work = sys.argv[1]
def iso(s):
    # k6 writes nanoseconds and a local offset.
    d = datetime.fromtimestamp(s, timezone.utc)
    return d.strftime("%Y-%m-%dT%H:%M:%S.") + f"{d.microsecond:06d}123Z"
points = []
def req(name, end, ms, status):
    points.append({"type": "Point", "metric": "http_req_duration", "data": {"time": iso(end), "value": ms, "tags": {"name": name, "status": str(status)}}})
def outcome(end, value):
    points.append({"type": "Point", "metric": "listing_outcomes", "data": {"time": iso(end), "value": 1, "tags": {"outcome": value}}})
for s in range(1000, 1030):
    req("checkout_cart", s + 0.05, 50, 200)
for s in (1001, 1005, 1026):
    req("listing", s + 0.2, 200, 200); outcome(s + 0.2, "full")
req("listing", 1014.1, 100, 503); outcome(1014.1, "unavailable")
req("listing", 1018.0, 5000, 200); outcome(1018.0, "degraded")
req("listing", 1024.0, 300, 200); outcome(1024.0, "degraded")
req("checkout", 1015.9, 900, 201)
req("checkout", 1016.5, 0, 0)
req("other", 1016.5, 99999, 500)
with open(f"{work}/points.json", "w") as f:
    f.write('{"type": "Metric", "metric": "http_req_duration", "data": {}}\n')
    for p in points:
        f.write(json.dumps(p) + "\n")
json.dump([{"event": "run_start", "at": 1000000}, {"event": "fault_start", "at": 1010000}, {"event": "fault_end", "at": 1020000}], open(f"{work}/events.json", "w"))
EOF
expect "report: the fault figures" 0 '"listings_after_grace": 2, "listings_after_grace_slower_than_grace": 1, "seconds_after_end_to_last_listing_not_full": 4.0' -- python3 -I "$load/overload_report.py" "$work/points.json" "$work/events.json" "$work/report.json"
expect "report: the order of the fault and its network error" 0 '"checkout": {"requests": 2, "p95_ms": 900, "max_ms": 900, "errors_5xx_or_network": 1}' -- python3 -I "$load/overload_report.py" "$work/points.json" "$work/events.json"
expect "report: a bucket of the fault" 0 '    10 |    2   5000   5000   0 |    5     50     50   0 | -                      | unavailable 1' -- python3 -I "$load/overload_report.py" "$work/points.json" "$work/events.json"
expect "report: a request of another name is not counted" 0 '"listing": {"requests": 6, "p95_ms": 5000, "max_ms": 5000, "errors_5xx_or_network": 0}' -- python3 -I "$load/overload_report.py" "$work/points.json" "$work/events.json"
# k6 drops the trailing zeros of the second: 5 digits and an offset, or none at all.
expect "report: the times of k6 with 5 digits, none and an offset" 0 "[1.5, 2.0, 3.0]" -- python3 -I -c "
import sys
sys.path.insert(0, '$load')
import overload_report as r
base = r.epoch('2026-12-01T08:41:41+00:00')
print([round(r.epoch(t) - base, 3) for t in ('2026-12-01T08:41:42.5+00:00', '2026-12-01T08:41:43Z', '2026-12-01T09:41:44.000000123+01:00')])"
expect "report: no points file" 2 "cannot read the points" -- python3 -I "$load/overload_report.py" "$work/none.json" "$work/events.json"
: > "$work/empty.json"
expect "report: no point of a request" 2 "has no point of a request" -- python3 -I "$load/overload_report.py" "$work/empty.json" "$work/events.json"
expect "report: broken events" 2 "cannot read the events" -- python3 -I "$load/overload_report.py" "$work/points.json" "$work/empty.json"

# The probe against a local server: the page names two files, one of them answers 404 for the first second of the run.
cat > "$work/server.py" << 'EOF'
import http.server, sys, time
start = time.monotonic()
class Handler(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        if self.path == "/c/page":
            body = b'<script src="/_next/static/chunks/a-1.js"></script><link href="/_next/static/css/b-2.css" rel="stylesheet">'
            self.send_response(200); self.end_headers(); self.wfile.write(body)
        elif self.path == "/_next/static/chunks/a-1.js" and time.monotonic() - start < 1.0:
            self.send_response(404); self.end_headers()
        elif self.path.startswith("/_next/static/"):
            self.send_response(200); self.end_headers(); self.wfile.write(b"x")
        else:
            self.send_response(500); self.end_headers()
    def log_message(self, *args):
        pass
server = http.server.HTTPServer(("127.0.0.1", 0), Handler)
print(server.server_port, flush=True)
server.serve_forever()
EOF
python3 -I "$work/server.py" > "$work/port" &
server=$!
until [ -s "$work/port" ]; do sleep 0.1; done
port="$(cat "$work/port")"
# shellcheck disable=SC2016 # the arguments expand in the inner shell
expect "probe: the run ends after its seconds" 0 "ended" -- sh -c 'python3 -I "$1" run --base "http://127.0.0.1:$2" --page /c/page --page /broken --out "$3" --interval 0.2 --seconds 2 && echo ended' probe "$load/deploy_probe.py" "$port" "$work/probe.log"
kill "$server"
wait "$server" 2> /dev/null
upgrade_end="$(python3 -I -c 'import json, sys; print(json.loads(open(sys.argv[1]).readline())["at"])' "$work/probe.log")"
expect "probe: pages whose file gave 404" 0 '"pages_with_404_file": ' -- python3 -I "$load/deploy_probe.py" report "$work/probe.log" --upgrade-end "$upgrade_end"
expect "probe: the window is under the second of the missing file" 0 '"window_s": 0.' -- python3 -I "$load/deploy_probe.py" report "$work/probe.log" --upgrade-end "$upgrade_end"
expect "probe: a page that answers 500" 0 '"/broken": {' -- python3 -I "$load/deploy_probe.py" report "$work/probe.log" --upgrade-end "$upgrade_end"
expect "probe: none of them 10 s after the upgrade" 0 '"pages_with_404_file_later_than_10s_after_upgrade": 0' -- python3 -I "$load/deploy_probe.py" report "$work/probe.log" --upgrade-end "$upgrade_end"
expect "probe: all of them when the upgrade ended 20 s before" 0 '"pages_with_404_file_later_than_10s_after_upgrade": ' -- python3 -I "$load/deploy_probe.py" report "$work/probe.log" --upgrade-end "$((upgrade_end - 20000))"
missing="$(python3 -I "$load/deploy_probe.py" report "$work/probe.log" --upgrade-end "$((upgrade_end - 20000))" | python3 -I -c 'import json, sys; r = json.load(sys.stdin); print(r["pages_with_404_file"] > 0 and r["pages_with_404_file"] == r["pages_with_404_file_later_than_10s_after_upgrade"] and r["pages_5xx_or_network"] > 0)')"
expect "probe: the counts agree" 0 "True" -- echo "$missing"
expect "probe: no log" 2 "cannot read the log" -- python3 -I "$load/deploy_probe.py" report "$work/none.log" --upgrade-end 0
echo 'not json' > "$work/bad.log"
expect "probe: a broken log" 2 "is not a record of the probe" -- python3 -I "$load/deploy_probe.py" report "$work/bad.log" --upgrade-end 0
expect "probe: an empty log" 2 "holds no page" -- python3 -I "$load/deploy_probe.py" report "$work/empty.json" --upgrade-end 0
expect "probe: no page" 2 "--page" -- python3 -I "$load/deploy_probe.py" run --base http://127.0.0.1:9 --out "$work/x.log"
expect "probe: wrong interval" 2 "--interval must be above 0" -- python3 -I "$load/deploy_probe.py" run --base http://127.0.0.1:9 --page / --out "$work/x.log" --interval 0

[ "$failed" -eq 0 ] || exit 1
echo "load-overload-check: ok"
