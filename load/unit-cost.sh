#!/bin/sh
# The unit cost of every path of the shop (docs/features/performance-program/spec.md, "Koszt jednostkowy"): each path alone, at a
# constant rate below saturation, its cache miss and its cache hit apart; the counters of the stack before and after every row,
# their difference divided by the views of the row, less the background of the stack idle. Only native counters of the stack:
# pg_stat_statements (SQL statements and their time), the search statistics of Elasticsearch by group (_stats/search?groups=*,
# the groups of docs/features/search/spec.md), INFO commandstats of Redis, the requests of Caddy in front of the API (the API
# calls of a page), MAIN.cache_* of varnishstat and the CPU time of every service (the cgroup of its container on compose,
# cAdvisor of the kubelet in the cluster). The table is written by load/baseline.py unit.
#
#   make load-unit-cost UNIT_OUT=<dir>      the stack of docker compose of this worktree (make up, the data loaded)
#   make -C infra/k8s measure MEASURE_STAGES=unit ...   the cluster: measure.sh starts the pod of the clients and runs this script
#                                           with UNIT_BACKEND=cluster (its header)
#
# Rows (in this order): idle (no traffic, the background), listing (store pages of the kinds leaf and department), search
# (phrase), filter (leaf_filter, phrase_filter), deep (home_deep, department_deep, phrase_deep) and product, each as -miss (every
# address once, a new list of addresses: what Varnish has not seen) and -hit (UNIT_HIT_ADDRESSES addresses in turn after one pass
# that warms them); the store pages go through Varnish, as the ingress sends them; cart (a guest cart: add one unit, read the cart
# and its page) and checkout (a guest order of one unit with the start of its payment) with load/unit.js; panel (the mix of the panel
# with load/panel.js; on the cluster only with UNIT_PANEL_MIX). The cache state of every page is in the table (the share of the
# misses), so a page that was warm is seen.
#
#   UNIT_OUT (required)      a directory for the results: <row>/{before,after}/ the raw counters, <row>/samples.jsonl or the
#                            result of k6, unit.md and unit.json the table
#   UNIT_RATE=10             views per second of every row; UNIT_SECONDS=90 the length of a row (and of idle)
#   UNIT_ROWS                the rows to run (default all, idle always first: without it nothing is subtracted)
#   UNIT_HIT_ADDRESSES=10    the addresses of a -hit row
#   UNIT_SEED=<unix time>    the seed of the list of addresses (baseline.py urls --seed); a new one gives addresses Varnish has not seen
#   UNIT_STORE_URL           compose: the address k6 sends the pages and the BFF to (default http://store:3000, no cache; http://varnish
#                            for the shell of the cart, a page of Varnish like the ingress sends it)
#   UNIT_PANEL_MIX           a mix file of load/panel_mix.py (compose: drawn when not given)
#   UNIT_BACKEND=compose|cluster; cluster also: UNIT_POD (the pod of the clients: containers py and k6, /w shared, the token
#                            of the panel in /token), KUBECONFIG, KUBE_NAMESPACE=shop, UNIT_STORE_ORIGIN (the public address of the
#                            store, the Origin the BFF accepts), UNIT_EXCLUDE (a prefix of pod names left out of the CPU: the pod of
#                            the clients)
#
# The shop is written to by the rows cart and checkout (guest carts and orders, as the scenario shop) and nothing else; nothing
# is reset (pg_stat_statements neither: the difference of its counters is used; a row in which it evicted statements is marked).
# Exit codes: 0 the table is written (failed requests are in it); 1 a row could not run or the table could not be written;
# 2 wrong settings or no stack.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/.." && pwd)"
# tools.sh (the pinned images) finds the repository by REPO_ROOT.
export REPO_ROOT="$repo"
# shellcheck source=k6.sh
. "$here/k6.sh"

fail() { echo "unit-cost: $1" >&2; exit "${2:-2}"; }

out="${UNIT_OUT:-}"
[ -n "$out" ] || fail "set UNIT_OUT (a directory for the results)"
mkdir -p "$out" || fail "cannot create $out"
out="$(cd "$out" && pwd)"
rate="${UNIT_RATE:-10}"
seconds="${UNIT_SECONDS:-90}"
hit="${UNIT_HIT_ADDRESSES:-10}"
seed="${UNIT_SEED:-$(date -u +%s)}"
backend="${UNIT_BACKEND:-compose}"
# The order of the run: panel right after idle, while the session the cluster logged in at the start of the pod is fresh
# (Keycloak ends a session of the panel after 15 min without use).
all_rows="idle panel listing-miss listing-hit search-miss search-hit filter-miss filter-hit deep-miss deep-hit product-miss product-hit cart checkout"
rows="${UNIT_ROWS:-$all_rows}"
for n in "$rate" "$seconds" "$hit" "$seed"; do
  case "$n" in "" | *[!0-9]* | 0*) fail "not a positive number: '$n'" ;; esac
done
for row in $rows; do
  case " $all_rows " in *" $row "*) ;; *) fail "an unknown row: $row (the rows: $all_rows)" ;; esac
done
# Always idle, and every row in the order of all_rows, whatever the order of UNIT_ROWS.
wanted=" idle $rows "
rows=
for row in $all_rows; do
  case "$wanted" in *" $row "*) rows="${rows:+$rows }$row" ;; esac
done
count=$((rate * seconds))
command -v python3 > /dev/null 2>&1 || fail "python3 is not installed"

# The clients and the counters of a backend: py <shell> runs in the client with curl and Python (/w its directory, B the
# command of baseline.py), k6 <env...> -- <script> runs k6 there (/w its /out), pull <file of /w> <local file> copies a result,
# counters <dir> writes one snapshot of the counters.
case "$backend" in
  compose)
    command -v docker > /dev/null 2>&1 || fail "docker is not installed"
    api_container="$(docker compose ps -q api 2> /dev/null | head -n 1 || true)"
    [ -n "$api_container" ] || fail "the API of the stack is not running (make up first)"
    network="$(docker inspect --format '{{range $name, $_ := .NetworkSettings.Networks}}{{$name}}{{"\n"}}{{end}}' "$api_container" | head -n 1)"
    [ -n "$network" ] || fail "cannot find the network of the API container"
    store_origin="$(docker compose exec -T store printenv STORE_URL 2> /dev/null || true)"
    [ -n "$store_origin" ] || fail "the store of the stack is not running or has no STORE_URL"
    # shellcheck source=../infra/k8s/scripts/tools.sh
    . "$repo/infra/k8s/scripts/tools.sh"
    work="$(mktemp -d)"
    secrets="$(mktemp -d)"
    name="unit-cost-$$"
    # shellcheck disable=SC2329 # run by the trap
    cleanup() {
      docker rm -f "$name-py" "$name-k6" > /dev/null 2>&1 || true
      rm -rf "$work" "$secrets"
    }
    trap cleanup EXIT
    trap 'exit 130' INT TERM
    # The clients run as the user of the host (the files of /w stay removable), only apk as root.
    docker run -d --name "$name-py" --network "$network" -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$work:/w" -v "$repo/load:/load:ro" \
      --entrypoint sleep "$PYTHON_IMAGE" 86400 > /dev/null
    docker exec -u 0 "$name-py" apk add --no-cache curl > /dev/null || fail "cannot install curl in the client" 1
    docker run -d --name "$name-k6" --network "$network" -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$repo/load:/load:ro" -v "$work:/out" \
      -v "$secrets:/token:ro" --entrypoint sleep "$K6_IMAGE" 86400 > /dev/null
    py() { docker exec -w /w "$name-py" sh -c "B='python3 /load/baseline.py'; $1"; }
    k6() {
      envs=
      while [ "$1" != -- ]; do envs="$envs -e $1"; shift; done
      shift
      # shellcheck disable=SC2086 # the -e options are separate words
      docker exec -w /out $envs "$name-k6" k6 run --quiet "/load/$1"
    }
    pull() { cp "$work/$1" "$2"; }
    k6_store="STORE_URL=${UNIT_STORE_URL:-http://store:3000}"
    k6_checkout="CHECKOUT_URL=http://store:3000"
    k6_api="API_URL=http://api"
    k6_keycloak="KEYCLOAK_URL=http://keycloak:8080"
    dc() { docker compose exec -T "$@"; }
    counters() {
      dc postgres psql -X -U postgres -d postgres -At -F ' ' -c "select (select coalesce(sum(calls), 0) from pg_stat_statements s join pg_database d on d.oid = s.dbid where d.datname = 'shop'), (select coalesce(sum(total_exec_time), 0) from pg_stat_statements s join pg_database d on d.oid = s.dbid where d.datname = 'shop'), (select dealloc from pg_stat_statements_info)" > "$1/pg.txt" 2> /dev/null || rm -f "$1/pg.txt"
      # shellcheck disable=SC2016 # expanded in the container
      dc elasticsearch sh -c 'curl -s -u "shop:$ELASTICSEARCH_PASSWORD" "http://localhost:9200/products*/_stats/search?groups=*&filter_path=_all.total.search"' > "$1/es.json" 2> /dev/null || rm -f "$1/es.json"
      # shellcheck disable=SC2016 # expanded in the container
      dc redis sh -c 'REDISCLI_AUTH="$REDIS_PASSWORD" redis-cli INFO commandstats' > "$1/redis.txt" 2> /dev/null || rm -f "$1/redis.txt"
      dc api php -r 'echo file_get_contents("http://localhost:9180/metrics");' 2> /dev/null | grep '^caddy_http_request_duration_seconds_count' > "$1/caddy.txt" || rm -f "$1/caddy.txt"
      dc varnish varnishstat -1 -f MAIN.client_req -f MAIN.cache_hit -f MAIN.cache_miss > "$1/varnish.txt" 2> /dev/null || rm -f "$1/varnish.txt"
      # The CPU time of every container of the stack since it started (cgroup v2): docker stats gives only the share of a moment.
      : > "$1/cpu.txt"
      docker compose ps --format '{{.Service}} {{.ID}}' 2> /dev/null | while read -r service id; do
        usec="$(docker exec "$id" sh -c 'cat /sys/fs/cgroup/cpu.stat' 2> /dev/null | sed -n 's/^usage_usec //p')"
        [ -z "$usec" ] || echo "$service $usec" >> "$1/cpu.txt"
      done
    }
    ;;
  cluster)
    pod="${UNIT_POD:-}"
    [ -n "$pod" ] || fail "the backend cluster needs UNIT_POD (the pod of the clients started by measure.sh)"
    store_origin="${UNIT_STORE_ORIGIN:-}"
    [ -n "$store_origin" ] || fail "the backend cluster needs UNIT_STORE_ORIGIN"
    exclude="${UNIT_EXCLUDE:-perf-measure}"

    # shellcheck source=../infra/k8s/scripts/tools.sh
    . "$repo/infra/k8s/scripts/tools.sh"
    require_kubeconfig unit-cost
    namespace="${KUBE_NAMESPACE:-shop}"
    kc() { kubectl -n "$namespace" "$@"; }
    py() { kc exec "$pod" -c py -- sh -c "cd /w && B='python3 /m/baseline.py'; $1" < /dev/null; }
    k6() {
      script=
      args=
      while [ "$1" != -- ]; do args="$args $1"; shift; done
      script="$2"
      # shellcheck disable=SC2086 # the settings are separate words
      kc exec "$pod" -c k6 -- env $args sh -c "cd /tmp/l/load && k6 run --quiet $script" < /dev/null
    }
    # A file of the pod that is missing leaves no empty file behind (an empty result would read as a broken one).
    pull() {
      if kc exec "$pod" -c py -- cat "/w/$1" > "$2.part" < /dev/null; then
        mv "$2.part" "$2"
      else
        rm -f "$2.part"
        return 1
      fi
    }
    k6_store="STORE_URL=http://store:3000"
    k6_checkout="CHECKOUT_URL=http://store-checkout:3000"
    k6_api="API_URL=http://api"
    k6_keycloak="KEYCLOAK_URL=http://keycloak:8080"
    pods_of() { kc get pods -l "app.kubernetes.io/name=$1" --field-selector=status.phase=Running -o 'jsonpath={range .items[*]}{.metadata.name}{"\n"}{end}' < /dev/null; }
    counters() {
      kc exec postgres-0 -c postgres -- psql -X -U postgres -d postgres -At -F ' ' -c "select (select coalesce(sum(calls), 0) from pg_stat_statements s join pg_database d on d.oid = s.dbid where d.datname = 'shop'), (select coalesce(sum(total_exec_time), 0) from pg_stat_statements s join pg_database d on d.oid = s.dbid where d.datname = 'shop'), (select dealloc from pg_stat_statements_info)" > "$1/pg.txt" 2> /dev/null < /dev/null || rm -f "$1/pg.txt"
      # shellcheck disable=SC2016 # expanded in the container
      kc exec statefulset/elasticsearch -- sh -c 'curl -s -u "shop:$ELASTICSEARCH_PASSWORD" "http://localhost:9200/products*/_stats/search?groups=*&filter_path=_all.total.search"' > "$1/es.json" 2> /dev/null < /dev/null || rm -f "$1/es.json"
      kc exec statefulset/redis -- sh -c 'redis-cli INFO commandstats' > "$1/redis.txt" 2> /dev/null < /dev/null || rm -f "$1/redis.txt"
      # Every replica of the API and of Varnish: their counters are summed by baseline.py unit.
      : > "$1/caddy.txt"
      for p in $(pods_of api); do
        kc exec "$p" -c api -- php -r 'echo file_get_contents("http://localhost:9180/metrics");' 2> /dev/null < /dev/null | grep '^caddy_http_request_duration_seconds_count' >> "$1/caddy.txt" || true
      done
      : > "$1/varnish.txt"
      for p in $(pods_of varnish); do
        kc exec "$p" -- varnishstat -1 -f MAIN.client_req -f MAIN.cache_hit -f MAIN.cache_miss >> "$1/varnish.txt" 2> /dev/null < /dev/null || true
      done
      : > "$1/cpu.prom"
      for node in $(kc get nodes -o 'jsonpath={range .items[*]}{.metadata.name}{"\n"}{end}' < /dev/null); do
        kc get --raw "/api/v1/nodes/$node/proxy/metrics/cadvisor" < /dev/null 2> /dev/null |
          grep '^container_cpu_usage_seconds_total{' | grep "namespace=\"$namespace\"" | grep -v "pod=\"$exclude" >> "$1/cpu.prom" || true
      done
    }
    ;;
  *) fail "UNIT_BACKEND is compose or cluster, got '$backend'" ;;
esac

# snapshot <row> before|after: the counters and the time of the moment (the background is subtracted per second).
snapshot() {
  dir="$out/$1/$2"
  mkdir -p "$dir"
  date +%s > "$dir/time.txt"
  counters "$dir"
}

status=0
problem() { echo "unit-cost: $1" >&2; status=1; }

kinds_of() {
  case "$1" in
    listing) echo leaf,department ;;
    search) echo phrase ;;
    filter) echo leaf_filter,phrase_filter ;;
    deep) echo home_deep,department_deep,phrase_deep ;;
    product) echo product ;;
  esac
}

# The list of addresses: every kind of listing in turn (9 kinds) and the products, enough for count new addresses of the row with
# one kind (search). Read once, before the first row of pages.
urls_ready=0
urls() {
  [ "$urls_ready" = 0 ] || return 0
  py "\$B urls http://varnish http://varnish urls.json --listings $((count * 9)) --products $count --seed $seed" ||
    fail "the list of addresses could not be drawn (see above)" 1
  pull urls.json "$out/urls.json"
  urls_ready=1
}

data_ready=0
data() {
  [ "$data_ready" = 0 ] || return 0
  k6 "$k6_store" "$k6_checkout" "$k6_api" "STORE_ORIGIN=$store_origin" UNIT_DATA_OUT=/out/unit-data.json -- unit.js > "$out/unit-data.txt" 2>&1 ||
    fail "the products of the rows cart and checkout could not be read (see $out/unit-data.txt)" 1
  data_ready=1
}

# The results of an earlier run in the same UNIT_OUT never join the table of this one.
for row in $all_rows; do rm -rf "${out:?}/$row"; done
rm -f "$out/unit.md" "$out/unit.json"
for row in $rows; do
  mkdir -p "$out/$row"
  echo "unit-cost: $row (from $(date +%H:%M:%S))"
  case "$row" in
    idle)
      snapshot "$row" before
      sleep "$seconds"
      snapshot "$row" after
      ;;
    *-miss | *-hit)
      urls
      path="${row%-*}"
      kinds="$(kinds_of "$path")"
      # Every address once (--fit: a kind with fewer addresses than the row ends sooner; the views count them), or the -hit addresses in turn.
      reuse=--fit
      # baseline.py appends to its samples: a file of its own per row.
      py "rm -f $row.jsonl $row.jsonl.meta.json warm.jsonl"
      if [ "${row##*-}" = hit ]; then
        reuse="--reuse $hit"
        # One pass over the addresses of the row first: the measured run then reads them from Varnish.
        py "\$B run urls.json warm.jsonl --mode open --rate $rate --duration $(((hit + rate - 1) / rate)) --kinds $kinds --target store --reuse $hit" > "$out/$row/warm.txt" 2>&1 || true
      fi
      snapshot "$row" before
      code=0
      py "\$B run urls.json $row.jsonl --mode open --rate $rate --duration $seconds --kinds $kinds --target store $reuse" > "$out/$row/run.txt" 2>&1 || code=$?
      snapshot "$row" after
      # Exit 1 is a run with failed requests: a result, counted in the table.
      [ "$code" -le 1 ] || problem "the row $row ended with exit $code (see $out/$row/run.txt)"
      pull "$row.jsonl" "$out/$row/samples.jsonl" || problem "the row $row left no samples"
      ;;
    cart | checkout)
      data
      py "rm -f unit.json"
      snapshot "$row" before
      code=0
      k6 "$k6_store" "$k6_checkout" "$k6_api" "STORE_ORIGIN=$store_origin" UNIT_DATA=/out/unit-data.json "UNIT_FLOW=$row" "UNIT_RATE=$rate" \
        "UNIT_SECONDS=$seconds" -- unit.js > "$out/$row/k6.txt" 2>&1 || code=$?
      snapshot "$row" after
      [ "$code" = 0 ] || [ "$code" = 99 ] || problem "the row $row: k6 exit $code (see $out/$row/k6.txt)"
      pull unit.json "$out/$row/unit.json" || problem "the row $row left no result"
      ;;
    panel)
      if [ "$backend" = compose ]; then
        port() { docker compose port "$1" "$2" 2> /dev/null | sed 's/.*://' || true; }
        keycloak_host="http://localhost:$(port keycloak 8080)"
        admin_url="http://localhost:$(port admin 5173)"
        [ "$admin_url" != "http://localhost:" ] || admin_url="http://localhost:5173"
        python3 -I "$repo/e2e/support/kc_login.py" staff --json --account test-admin --keycloak "$keycloak_host" --admin "$admin_url" > "$secrets/token.json" ||
          { problem "the row panel: the test account test-admin could not log in"; continue; }
        chmod 644 "$secrets/token.json"
        if [ -n "${UNIT_PANEL_MIX:-}" ]; then
          cp "$UNIT_PANEL_MIX" "$work/mix.json" || { problem "the row panel: cannot read $UNIT_PANEL_MIX"; continue; }
        else
          python3 -I "$here/panel_mix.py" --api "http://localhost:$(port api 80)" --store "http://localhost:$(port store 3000)" \
            --token-file "$secrets/token.json" --out "$work/mix.json" > "$out/panel/mix.txt" 2>&1 ||
            { problem "the row panel: the mix could not be drawn (see $out/panel/mix.txt)"; continue; }
        fi
      else
        if [ -z "${UNIT_PANEL_MIX:-}" ]; then
          echo "unit-cost: the row panel needs UNIT_PANEL_MIX on the cluster (a mix of load/panel_mix.py); skipped" >&2
          rm -rf "${out:?}/panel"
          continue
        fi
        kc exec -i "$pod" -c py -- sh -c 'cat > /w/mix.json' < "$UNIT_PANEL_MIX" || { problem "the row panel: the mix could not be copied"; continue; }
      fi
      pull mix.json "$out/panel/mix.json" || true
      py "rm -f panel.json"
      snapshot "$row" before
      code=0
      k6 "$k6_store" "$k6_api" "$k6_keycloak" PANEL_MIX=/out/mix.json PANEL_TOKEN=/token/token.json "PANEL_RATE=$rate" "PANEL_SECONDS=$seconds" \
        -- panel.js > "$out/$row/k6.txt" 2>&1 || code=$?
      snapshot "$row" after
      [ "$code" = 0 ] || [ "$code" = 99 ] || problem "the row panel: k6 exit $code (see $out/$row/k6.txt)"
      pull panel.json "$out/$row/panel.json" || problem "the row panel left no result"
      ;;
  esac
done

{
  echo "backend=$backend rate=$rate seconds=$seconds hit_addresses=$hit seed=$seed rows=$rows"
  echo "revision=$(git -C "$repo" rev-parse HEAD 2> /dev/null || echo unknown)"
} > "$out/unit-parameters.txt"
python3 -I "$here/baseline.py" unit "$out" > /dev/null || fail "the table could not be written" 1
echo "unit-cost: the table in $out/unit.md"
exit "$status"
