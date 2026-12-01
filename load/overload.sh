#!/bin/sh
# The overload runs of PERF-3 (docs/features/overload-protection/spec.md, K3-K5, K7, K9) on the running stack of docker
# compose (the project of COMPOSE_PROJECT_NAME, by default the one of .env): load/overload.js in a container on the network
# of the stack, and FAULT_AT seconds after its start a fault of a service for FAULT_SECONDS seconds; then the report of
# load/overload_report.py (5 s buckets, the figures of the criteria). The fault is always undone, also when the run fails or
# is interrupted.
#
#   sh load/overload.sh <fault> <results directory>
#
# fault: none, es-pause (docker compose pause elasticsearch), es-stop (stop, then start), redis-pause (pause redis).
# The settings of overload.js (SHOP_URLS, SHOP_URL_OFFSET, LISTING_TARGET, LISTING_RATE, LISTING_DROP_RATE, CHECKOUT_RATE,
# OVERLOAD_SECONDS, LOAD_IP_ROUND, CHECKOUT_URL: by default the store-checkout of the profile checkout, DISCOVER_*) are passed on; SHOP_URLS is a file on the host (copied into the results).
# FAULT_AT (50) and FAULT_SECONDS (60) place the fault. OVERLOAD_WITH: a command run in the background for the time of the
# run that ends by itself (e.g. the panel: "PANEL_RUNS=1 PANEL_SECONDS=180 sh load/panel.sh w7"); the script waits for it after
# k6 (an interrupt stops only its shell, not the containers it started); its output goes to <results>/with.log.
# Exit code: the one of k6 (0, 99 a threshold failed: a checkout was not sent), or 2 for a wrong call or a stack that is
# not running, 3 when the fault could not be undone.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=k6.sh
. "$here/k6.sh"

fail() { echo "overload: $1" >&2; exit 2; }

[ "$#" -eq 2 ] || fail "usage: sh load/overload.sh <none|es-pause|es-stop|redis-pause> <results directory>"
fault="$1" out="$2"
case "$fault" in none | es-pause | es-stop | redis-pause) ;; *) fail "the fault is none, es-pause, es-stop or redis-pause, got '$fault'" ;; esac
[ -n "${SHOP_URLS:-}" ] && [ -r "$SHOP_URLS" ] || fail "SHOP_URLS must be the file of 'python3 load/baseline.py urls <api> <store> FILE --listings N'"
fault_at="${FAULT_AT:-50}" fault_seconds="${FAULT_SECONDS:-60}" seconds="${OVERLOAD_SECONDS:-180}"
for value in "$fault_at" "$fault_seconds" "$seconds"; do
  case "$value" in "" | *[!0-9]*) fail "FAULT_AT, FAULT_SECONDS and OVERLOAD_SECONDS are whole seconds, got '$value'" ;; esac
done
[ "$fault" = none ] || [ $((fault_at + fault_seconds)) -lt "$seconds" ] || fail "the fault (FAULT_AT + FAULT_SECONDS) must end before the run (OVERLOAD_SECONDS $seconds)"
command -v docker > /dev/null 2>&1 || fail "docker is not installed"
command -v python3 > /dev/null 2>&1 || fail "python3 is not installed"
store_container="$(docker compose ps -q store 2> /dev/null | head -n 1 || true)"
[ -n "$store_container" ] || fail "the store of the stack is not running (make up first)"
network="$(docker inspect --format '{{range $name, $_ := .NetworkSettings.Networks}}{{$name}}{{"\n"}}{{end}}' "$store_container" | head -n 1)"
origin="$(docker compose exec -T store printenv STORE_URL | tr -d '\r\n')"
[ -n "$network" ] && [ -n "$origin" ] || fail "cannot read the network or the STORE_URL of the store container"
# The checkout goes through the server of the checkout (R6), as in the cluster: the compose profile `checkout`.
if [ -z "${CHECKOUT_URL:-}" ]; then
  [ -n "$(docker compose ps -q store-checkout 2> /dev/null | head -n 1 || true)" ] \
    || fail "store-checkout is not running: start the stack with the profile checkout, or set CHECKOUT_URL"
  CHECKOUT_URL=http://store-checkout:3000
  export CHECKOUT_URL
fi

mkdir -p "$out"
out="$(cd "$out" && pwd)"
cp "$SHOP_URLS" "$out/urls.json"
events="$out/events.json"
printf '[\n' > "$events"
event() { printf '{"event": "%s", "at": %s},\n' "$1" "$(python3 -c 'import time; print(int(time.time() * 1000))')" >> "$events"; }

service="" broken=0
case "$fault" in es-*) service=elasticsearch ;; redis-pause) service=redis ;; esac
undo() {
  [ "$broken" = 1 ] || return 0
  case "$fault" in
    es-pause | redis-pause) docker compose unpause "$service" > /dev/null ;;
    es-stop) docker compose start "$service" > /dev/null ;;
  esac
  broken=0
  event fault_end
}
with_pid=""
# shellcheck disable=SC2329 # called by the trap on EXIT
cleanup() {
  undo || { echo "overload: the fault of $service could not be undone: bring the service back by hand" >&2; exit 3; }
  [ -z "$with_pid" ] || kill "$with_pid" 2> /dev/null || true
}
trap cleanup EXIT
trap 'exit 130' INT TERM

options=""
for name in LOAD_IP_ROUND SHOP_URL_OFFSET LISTING_TARGET LISTING_RATE LISTING_DROP_RATE CHECKOUT_RATE CHECKOUT_URL DISCOVER_CHUNKS DISCOVER_CHUNK_COUNT DISCOVER_PRODUCTS; do
  value="$(printenv "$name" || true)"
  [ -z "$value" ] || options="$options -e $name=$value"
done

if [ -n "${OVERLOAD_WITH:-}" ]; then
  sh -c "$OVERLOAD_WITH" > "$out/with.log" 2>&1 &
  with_pid=$!
fi

echo "overload: fault $fault at ${fault_at}s for ${fault_seconds}s of a ${seconds}s run, k6 on $network, results in $out"
event run_start
# shellcheck disable=SC2086 # the options of k6 are separate words
k6_run "$network" "$out" overload.js -e STORE_URL=http://store:3000 -e API_URL=http://api -e "STORE_ORIGIN=$origin" \
  -e SHOP_URLS=/out/urls.json -e "OVERLOAD_SECONDS=$seconds" -e K6_OUT=json=/out/points.json $options > "$out/k6.log" 2>&1 &
k6_pid=$!

if [ "$fault" != none ]; then
  # The setup of k6 (the data of the run) comes before the scenarios: the fault is timed from the first request.
  until [ -s "$out/points.json" ] || ! kill -0 "$k6_pid" 2> /dev/null; do sleep 1; done
  sleep "$fault_at"
  if kill -0 "$k6_pid" 2> /dev/null; then
    event fault_start
    broken=1
    case "$fault" in
      es-pause | redis-pause) docker compose pause "$service" > /dev/null ;;
      es-stop) docker compose stop "$service" > /dev/null ;;
    esac
    sleep "$fault_seconds"
    undo
  fi
fi

status=0
wait "$k6_pid" || status=$?
if [ -n "$with_pid" ]; then
  wait "$with_pid" || echo "overload: OVERLOAD_WITH ended with an error, see $out/with.log" >&2
  with_pid=""
fi
event run_end
# The events are a JSON array: the last comma goes.
python3 -c 'import sys; p = sys.argv[1]; t = open(p).read().rstrip().rstrip(","); open(p, "w").write(t + "\n]\n")' "$events"
tail -n 1 "$out/k6.log"
python3 -I "$here/overload_report.py" "$out/points.json" "$events" "$out/report.json" | tee "$out/report.txt"
exit "$status"
