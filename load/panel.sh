#!/bin/sh
# make load-panel: W7 (the panel under the load of its users) and P4 (what the panel costs the shop) of the performance program
# (PERF-7), against the running stack of docker compose (make up first, the data of the profile loaded: make seed-scale).
# One command: log in as the administrator (panel_token.py), draw the mix of requests from the data (panel_mix.py, once per
# output directory; PANEL_MIX reuses a file, so that the same mix is run before and after a change) and run k6 (panel.js)
# PANEL_RUNS times (default 3: the result is the median, the spread of the runs is reported next to it). The mix, the token's
# lifetime and every result are written together to PANEL_OUT.
#
#   sh load/panel.sh w7   the mix at PANEL_RATE requests per second (default 5, approved by the owner,
#                         spec decision D4) for PANEL_SECONDS (default 300), PANEL_RUNS times
#   sh load/panel.sh shop the shop alone (the "without the panel" side of p4: SHOP_LISTING_RATE and SHOP_CART_RATE), PANEL_RUNS runs: to find
#                         the rates the stack holds before p4, and as a baseline of the shop
#   sh load/panel.sh p4   the shop (SHOP_LISTING_RATE cold listings and SHOP_CART_RATE carts per second) without the panel and with
#                         it (the mix at PANEL_RATE, PANEL_WORST_VUS threads of the heaviest classes, default 8, and the boundaries
#                         of the sitemap cut by the command catalog:sitemap:cut every BOUNDARIES_EVERY seconds, default 30, and
#                         read by the endpoint at the same pace), PANEL_RUNS runs of each, alternating;
#                         the load of PostgreSQL and of the containers is sampled and written next to every run
#
# Settings (environment): PANEL_OUT (default a new directory in $TMPDIR), PANEL_MIX, PANEL_RUNS, PANEL_RATE, PANEL_SECONDS,
# PANEL_WORST_VUS, BOUNDARIES_EVERY, SHOP_LISTING_RATE, SHOP_CART_RATE, PANEL_USER / PANEL_PASSWORD / PANEL_TOTP_SECRET (the demo
# administrator by default), PANEL_PAUSE (seconds between two runs, default 60; the caches of listings expire in it).
# Exit codes: 0 done; 2 the setup is wrong (no stack, no token, no mix file, wrong mode); k6's own code otherwise (99: a check
# failed, 108: the run was aborted, e.g. the token could not be renewed).
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=k6.sh
. "$here/k6.sh"

fail() { echo "load-panel: $1" >&2; exit 2; }

mode="${1:-w7}"
case "$mode" in w7 | p4 | shop) ;; *) fail "the mode is w7, p4 or shop, got '$mode'" ;; esac
# P4 needs the addresses of the shop: checked before the long steps (the login and the draw of the mix).
if [ "$mode" != w7 ]; then
  [ -n "${SHOP_URLS_FILE:-}" ] && [ -r "$SHOP_URLS_FILE" ] || fail "$mode needs SHOP_URLS_FILE: the file of 'python3 load/baseline.py urls <api> <store> FILE --listings N' (N at least the listings of a run)"
fi
command -v docker > /dev/null 2>&1 || fail "docker is not installed"
command -v python3 > /dev/null 2>&1 || fail "python3 is not installed"

api_container="$(docker compose ps -q api 2> /dev/null | head -n 1 || true)"
[ -n "$api_container" ] || fail "the API of the stack is not running (make up and make seed-scale first)"
network="$(docker inspect --format '{{range $name, $_ := .NetworkSettings.Networks}}{{$name}}{{"\n"}}{{end}}' "$api_container" | head -n 1)"
[ -n "$network" ] || fail "cannot find the network of the API container"
host_port() { docker compose port "$1" "$2" 2> /dev/null | sed 's/.*://' || true; }
api_port="$(host_port api 80)"
keycloak_port="$(host_port keycloak 8080)"
admin_port="$(host_port admin 5173)"
[ -n "$api_port" ] && [ -n "$keycloak_port" ] || fail "the API or Keycloak has no published port"
api_host="http://localhost:$api_port"
keycloak_host="http://localhost:$keycloak_port"
admin_url="http://localhost:${admin_port:-5173}"

out="${PANEL_OUT:-${TMPDIR:-/tmp}/panel-$(date +%Y%m%d-%H%M%S)}"
mkdir -p "$out" || fail "cannot create $out"
runs="${PANEL_RUNS:-3}"
seconds="${PANEL_SECONDS:-300}"
rate="${PANEL_RATE:-5}"
pause="${PANEL_PAUSE:-60}"

# The account of the panel: the token and the way to renew it (the access token lives 5 minutes).
python3 -I "$here/panel_token.py" --keycloak "$keycloak_host" --admin-url "$admin_url" > "$out/token.json" || fail "no token of the administrator (see above)"

# The mix: drawn once and kept with the results; a given file is used as it is.
if [ -n "${PANEL_MIX:-}" ]; then
  [ -r "$PANEL_MIX" ] || fail "the mix file $PANEL_MIX does not exist or cannot be read"
  cp "$PANEL_MIX" "$out/mix.json"
elif [ ! -s "$out/mix.json" ]; then
  python3 -I "$here/panel_mix.py" --api "$api_host" --token-file "$out/token.json" --out "$out/mix.json" || fail "the mix could not be drawn (see above)"
fi

psql() { docker compose exec -T postgres psql -U postgres -d shop -At "$@"; }

# One snapshot of the counters of PostgreSQL (JSON, one line): the reads from disk and the hits of the shared buffers, the temporary
# bytes, the WAL and the statements of the database.
snapshot() {
  psql -c "select json_build_object('at', now(), 'blks_read', d.blks_read, 'blks_hit', d.blks_hit, 'temp_bytes', d.temp_bytes, 'xact_commit', d.xact_commit, 'tup_returned', d.tup_returned, 'wal_bytes', w.wal_bytes, 'io_read_bytes', (select coalesce(sum(read_bytes), 0) from pg_stat_io where backend_type = 'client backend'), 'io_reads', (select coalesce(sum(reads), 0) from pg_stat_io where backend_type = 'client backend')) from pg_stat_database d, pg_stat_wal w where d.datname = 'shop'"
}

# Samples every 5 seconds until the file $1.stop appears: the sessions of PostgreSQL by state and the CPU and memory of the containers.
sample() {
  while [ ! -e "$1.stop" ]; do
    {
      date +%s
      psql -F ' ' -c "select coalesce(state, 'none'), coalesce(wait_event_type, '-'), count(*) from pg_stat_activity where datname = 'shop' group by 1, 2" | sed 's/^/pg /'
      docker stats --no-stream --format '{{.Name}} {{.CPUPerc}} {{.MemUsage}}' "$(docker compose ps -q postgres)" "$(docker compose ps -q api)" "$(docker compose ps -q elasticsearch)" 2> /dev/null | sed 's/^/ct /'
    } >> "$1.samples" 2> /dev/null || true
    sleep 5
  done
}

# The cut of the boundaries runs, as the CronJob, the Job of the deployment and the worker run it, every BOUNDARIES_EVERY seconds during the
# run (the scan of the key of the products; the endpoint of the chunks only reads the published version).
# Every cut goes to cuts.txt of the run, one line each (time, exit code, end of the output); a failed cut does not stop the run, but the run
# fails at its end (a stack without the command must not pass for one measured with the cut).
cut_loop() {
  while [ ! -e "$1.stop" ]; do
    cut_code=0
    docker compose exec -T api bin/console catalog:sitemap:cut < /dev/null > "$1.cut" 2>&1 || cut_code=$?
    printf '%s %s %s\n' "$(date -u +%H:%M:%S)" "$cut_code" "$(tr -s '\n\r' '  ' < "$1.cut" | tail -c 200)" >> "$1.cuts"
    sleep "$2"
  done
}

# run_k6 <directory> <extra k6 options...>
run_k6() {
  dir="$1"
  shift
  mkdir -p "$dir"
  # A new login for every run: the session of the first one does not last through the six runs of p4 (Keycloak refused the renewal in the
  # last one), and a run that cannot renew its token measures nothing.
  python3 -I "$here/panel_token.py" --keycloak "$keycloak_host" --admin-url "$admin_url" > "$out/token.json" || fail "no token of the administrator for $dir (see above)"
  cp "$out/mix.json" "$out/token.json" "$dir/"
  [ -z "${SHOP_URLS_FILE:-}" ] || cp "$SHOP_URLS_FILE" "$dir/shop-urls.json"
  rm -f "$dir.stop"
  snapshot > "$dir/pg-before.json" || true
  sample "$dir" &
  sampler=$!
  cutter=""
  if [ "${boundaries:-0}" -gt 0 ]; then
    cut_loop "$dir" "$boundaries" &
    cutter=$!
  fi
  code=0
  # shellcheck disable=SC2086 # the options of k6 are separate words
  k6_run "$network" "$dir" panel.js -e STORE_URL=http://store:3000 -e API_URL=http://api -e KEYCLOAK_URL=http://keycloak:8080 \
    -e PANEL_MIX=/out/mix.json -e PANEL_TOKEN=/out/token.json -e PANEL_RATE="$run_rate" -e PANEL_SECONDS="$seconds" "$@" > "$dir/k6.txt" 2>&1 || code=$?
  touch "$dir.stop"
  # The token is a credential of the administrator (short-lived, but not for the results): it stays out of them.
  rm -f "$dir/token.json"
  snapshot > "$dir/pg-after.json" || true
  wait "$sampler" ${cutter:+"$cutter"} 2> /dev/null || true
  mv "$dir.samples" "$dir/samples.txt" 2> /dev/null || true
  rm -f "$dir.stop"
  if [ -n "$cutter" ]; then
    rm -f "$dir.cut"
    mv "$dir.cuts" "$dir/cuts.txt" 2> /dev/null || fail "no cut of the sitemap ran in $dir"
    ! grep -qv '^[0-9:]* 0 ' "$dir/cuts.txt" || fail "a cut of the sitemap failed in $dir: $(grep -v '^[0-9:]* 0 ' "$dir/cuts.txt" | head -n 1)"
  fi
  cat "$dir/k6.txt"
  [ -s "$dir/panel.json" ] || fail "k6 left no result in $dir (exit code $code): $(tail -n 3 "$dir/k6.txt" | tr '\n' ' ')"
  return "$code"
}

status=0
n=1
run_rate="$rate"
case "$mode" in
  w7)
    boundaries=0
    while [ "$n" -le "$runs" ]; do
      echo "load-panel: w7 run $n of $runs (rate $rate/s, $seconds s)"
      run_k6 "$out/w7-run$n" > /dev/null || status=$?
      [ "$n" -ge "$runs" ] || sleep "$pause"
      n=$((n + 1))
    done
    ;;
  shop)
    boundaries=0
    run_rate=0
    listing="${SHOP_LISTING_RATE:-2}"
    cart="${SHOP_CART_RATE:-5}"
    per_run="$(python3 -c "import math; print(math.ceil($listing * $seconds))")"
    sent="${SHOP_URL_OFFSET:-0}"
    while [ "$n" -le "$runs" ]; do
      echo "load-panel: shop run $n of $runs ($listing listings/s, $cart carts/s, $seconds s)"
      run_k6 "$out/shop-run$n" -e SHOP_URLS=/out/shop-urls.json -e SHOP_LISTING_RATE="$listing" -e SHOP_CART_RATE="$cart" -e SHOP_URL_OFFSET="$sent" > /dev/null || status=$?
      sent=$((sent + per_run))
      [ "$n" -ge "$runs" ] || sleep "$pause"
      n=$((n + 1))
    done
    ;;
  p4)
    listing="${SHOP_LISTING_RATE:-2}"
    cart="${SHOP_CART_RATE:-5}"
    worst="${PANEL_WORST_VUS:-8}"
    every="${BOUNDARIES_EVERY:-30}"
    shop_base="-e SHOP_URLS=/out/shop-urls.json -e SHOP_LISTING_RATE=$listing -e SHOP_CART_RATE=$cart"
    # Every run starts further in the list (the addresses of an earlier run would be warm), as many as a run uses.
    per_run="$(python3 -c "import math; print(math.ceil($listing * $seconds))")"
    sent="${SHOP_URL_OFFSET:-0}"
    # A first run of the shop alone that is not counted: the engines are cold after the earlier load (the first run of three was
    # 3 to 4 times slower than the others).
    warmup="${PANEL_WARMUP_SECONDS:-60}"
    if [ "$warmup" -gt 0 ]; then
      echo "load-panel: p4 warm-up of the shop ($warmup s, not counted)"
      run_rate=0
      boundaries=0
      saved_seconds="$seconds"
      seconds="$warmup"
      # shellcheck disable=SC2086
      run_k6 "$out/p4-warmup" -e SHOP_URLS=/out/shop-urls.json -e SHOP_LISTING_RATE="$listing" -e SHOP_CART_RATE="$cart" -e SHOP_URL_OFFSET="$sent" > /dev/null || true
      seconds="$saved_seconds"
      sent=$((sent + $(python3 -c "import math; print(math.ceil($listing * $warmup))")))
      sleep "$pause"
    fi
    while [ "$n" -le "$runs" ]; do
      shop="$shop_base -e SHOP_URL_OFFSET=$sent"
      sent=$((sent + per_run))
      echo "load-panel: p4 run $n of $runs without the panel (shop: $listing listings/s, $cart carts/s, $seconds s)"
      boundaries=0
      # shellcheck disable=SC2086
      run_rate=0
      # shellcheck disable=SC2086 # the options of k6 are separate words
      run_k6 "$out/p4-without-run$n" $shop > /dev/null || status=$?
      sleep "$pause"
      echo "load-panel: p4 run $n of $runs with the panel (mix $rate/s, $worst worst-case threads, boundaries every $every s)"
      boundaries="$every"
      run_rate="$rate"
      # shellcheck disable=SC2086
      shop="$shop_base -e SHOP_URL_OFFSET=$sent"
      sent=$((sent + per_run))
      # shellcheck disable=SC2086
      run_k6 "$out/p4-with-run$n" $shop -e PANEL_WORST_VUS="$worst" -e BOUNDARIES_EVERY="$every" > /dev/null || status=$?
      [ "$n" -ge "$runs" ] || sleep "$pause"
      n=$((n + 1))
    done
    ;;
esac

python3 -I "$here/panel_report.py" "$out" "$mode" | tee "$out/report.txt"
echo "load-panel: results in $out"
exit "$status"
