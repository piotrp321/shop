#!/bin/sh
# Measures the deployed shop from inside the cluster (docs/features/performance-program/spec.md): the catalog path, GET only (PERF-0:
# W1-W4, W8 and the rise of the rate towards W9), and the stage shop, the one scenario of the shop with its writes (load/shop.js):
# make -C infra/k8s measure MEASURE_OUT=<directory>.
# Only after the consent of the user in the conversation that names the operation and the host.
#
# It runs load/baseline.py (the tool of PERF-0) in a Job of the namespace, in the image python of tools.sh, and reads the shop
# through the Service varnish (the pages and the API, as the ingress does), so the shop can stay closed: the Jobs have their own rows in
# charts/shop/templates/network-policies.yaml, open or closed, while Traefik and Cloudflare stay out. The measurement therefore has no network of the Internet and no ingress in it; the
# times are those of the server. The stages but shop, unit and w13 write nothing to the shop (GET only; the data of the demo is not touched); w13 writes only the record of the verification (demo_data_verification); no
# stage changes the configuration or a resource limit, and the Jobs are deleted at the end (the pod needs 256 Mi, the curl is installed by apk).
#
# Stages (every one is written to MEASURE_OUT as <stage>.jsonl and <stage>.txt, the report of baseline.py; the log of the Job is
# measure.log; top.log: kubectl top of the pods and the node every 15 s, the pod of the measurement included): single (every address once cold, at once again warm), then open at the rates of MEASURE_RATES (product pages) and
# MEASURE_LISTING_RATES (listings leaf and leaf_filter), MEASURE_STEP_SECONDS each (a new list of addresses for each step), then burst of MEASURE_BURST addresses released together, three rounds.
# The stage w1 (not in the default) is W1 for every kind of address of the mix (the spec, "W1 dla rodzaju strony"): one list of
# MEASURE_W1_SAMPLES x 9 listings, then one open run per kind (w1-home, w1-home_deep, w1-department, w1-department_deep, w1-leaf,
# w1-leaf_filter, w1-phrase, w1-phrase_deep, w1-phrase_filter), store pages and API calls in turn, at MEASURE_W1_RATE requests per
# second (15, the rate of W1), each address once, until MEASURE_W1_SAMPLES (1000) samples of each target or the end of the list (the
# home page and the departments have few addresses: their percentiles are those of the whole run); up to 9 x 134 s. The report of
# every kind (w1-<kind>.txt) says in the column p99_basis whether its p99 rests on 1000 full cold samples.
# The stage unit (not in the default) is the unit cost of every path (load/unit-cost.sh, its header; load/README.md, "Koszt
# jednostkowy"): a Job $job-unit holds the clients (containers py and k6, the label perf-measure), the script on this computer runs
# every row in it and reads the counters of the cluster around the row (kubectl exec into postgres-0, elasticsearch, redis, every pod of
# the API and of Varnish; cAdvisor of every node through the API server); results in MEASURE_OUT/unit (unit.md the table). It WRITES
# guest carts and orders (the rows cart and checkout); the row panel needs MEASURE_UNIT_PANEL_MIX (a mix of load/panel_mix.py) and logs
# the test account test-admin in like the stage shop. MEASURE_UNIT_RATE=10 views per second, MEASURE_UNIT_SECONDS=90 per row (900 views, load/README.md "Koszt jednostkowy"),
# MEASURE_UNIT_ROWS (default all).
#
#   KUBECONFIG                the kubeconfig of the cluster (default ~/.kube/config); KUBE_NAMESPACE=shop
#   MEASURE_OUT (required)    an existing directory outside the repository for the results
#   MEASURE_RATES="2 5 10 20 40"   requests per second of the open steps of the product pages (an address is used once)
#   MEASURE_LISTING_RATES="1 2 4 8 16"   the same for the listings of the kinds leaf and leaf_filter
#   MEASURE_STAGES="single open burst"   the stages to run (a subset, e.g. "open" for the rise of the rate alone); the stage k6 is not
#                             in the default: it runs the ramp of load/saturate.js (k6, in its own Job) on the read mixes of MEASURE_K6_RUNS
#   MEASURE_K6_RUNS="read:home:10,category:20,product:35,search:25 product:product:100"   name:MIX of each ramp (no cart, no checkout:
#                             the stage writes nothing), MEASURE_K6_STEPS=8 MEASURE_K6_START=10 MEASURE_K6_RATE_STEP=10 MEASURE_K6_STEP_SECONDS=30
#                             (iterations per second of the first step, the rise per step), MEASURE_K6_MAX_VUS=300, the CPU of the pod 2
#                             Only the kinds home, category, product and search are accepted (cart POSTs): anything else is refused with exit 2
#                             before the cluster is touched.
#   The stage shop (not in the default) runs load/shop.js (k6, in its own Job, the CPU of the pod 2) against http://varnish (W10 through Varnish with
#   TRAFFIC=realistic, the decision of the owner of 2026-12-20: the pages with the Host of the public address of the store as the ingress
#   sends them, so the HTML cache of Varnish takes part; the cold path of the render is watched by W1 and W9; the routes of the checkout:
#   http://store-checkout:3000, as the ingress; shop-varnish.txt in MEASURE_OUT: the hits and misses of Varnish during the run), http://api
#   (the API itself, not Varnish) and http://keycloak:8080, with the public address of the store (the Origin the BFF accepts) read
#   from the Deployment store. It WRITES: guest orders (load-<n>@example.com), prices +1 gr and receipts of 1 unit through the panel
#   under the staff member of the token. Its metrics go to Grafana (Alloy, k6 output experimental-prometheus-rw) under the label
#   testid=<Job>; its result is shop.jsonl (the JSON of SHOP_RESULT), its log measure-shop.log. k6 exit 0 (every threshold held)
#   and 99 (a threshold failed: the result says which) are a measurement.
#   After the Job of the stage shop (also one that failed: its writes may have run; a Job that failed or timed out is deleted
#   first, its pod gone) W13 of the plan is checked by a Job $job-w13 in the image, the environment and the wait for Postgres of
#   the CronJob order-expiry, with its own resources (not in a pod that serves the shop) and the label perf-measure-w13, a client of
#   the services of data in templates/network-policies.yaml (the other Jobs of the script reach only the store, the API and Keycloak). Its two commands write nothing to the
#   data of the shop (a temporary table of the session and the record of the verification aside): bin/console demo-data:verify
#   --only-orders --wait-load-orders (the stock against the reservations and the movements, the totals
#   against the lines, a paid order with its reservation and a succeeded payment of its total, the line prices of every order past
#   the range of the generator, that every order of the generator exists, after no order of the scenario is new; an order past the
#   range of the generator, of the scenario or of a customer of the open shop, is no violation by its origin and goes through
#   the same checks) and bin/console app:messaging:check (its line "failed: 0"; a queue that stands is no violation of
#   W13). The log of the Job is w13.txt, the verdict w13=passed|failed in run-parameters.txt; a violation or a check that could
#   not run is a measurement without W13 (exit 1). Not checked: the index of the search against the database and duplicate
#   payments (two succeeded payments of one order); failed is read once, after demo-data:verify, so a message still in a queue
#   then (RabbitMQ, a retry) is not awaited.
#   After a run the check is SCOPED (demo-data:verify --scoped, MEASURE_W13=scoped): only the orders, payments, variants and
#   reservations that changed since the moment up to which the data is verified, which the database records (a full verification
#   at its start, every scoped one after it at its own start). It relies on that record and refuses (exit 1: "no full verification
#   is recorded", nothing checked) without it, so the FIRST thing of a window of measurements is a full verification of its initial
#   state, and the LAST (and any time the state is in doubt, after a generation of the data) another one:
#     make -C infra/k8s measure MEASURE_OUT=<dir> MEASURE_STAGES=w13 MEASURE_DEMO_PROFILE=<profile> MEASURE_W13_WAIT=0
#   The stage w13 alone runs only W13 (no measurement, no write but the record), the full one by default (MEASURE_W13=full):
#   the checks of the data as a whole (on the server profile its stock query alone took 38.5 s on 30M variants in EXPLAIN). The scoped one checks only what the run changed, but finds it by the times of rows that have no index (the history of the orders, the payments, the reservations, the stock records and movements): it reads those tables sequentially, about 10 GB on the server profile, 3 s in EXPLAIN with the tables in the cache of the operating system, so on a cold disk it is bounded by the speed of the disk.
#   MEASURE_DEMO_PROFILE (required with shop and w13)   the profile of the demo data on the cluster (demo-data:verify --demo-profile)
#   MEASURE_W13=scoped|full  the check of W13 (scoped after the stage shop, full for the stage w13 alone)
#   MEASURE_W13_WAIT=2400  seconds demo-data:verify waits until no order of the scenario is new (the payment time of 30 min and
#                             more), 0 to MEASURE_TIMEOUT
#   MEASURE_SHOP_PROFILE=nominal   the profile (nominal, capacity, overload, spike, soak)
#   MEASURE_SHOP_ENV="NAME=value ..."   other settings of load/shop.js (its header), e.g. "CAPACITY_SCALE=0.8 DISCOVER_PRODUCTS=600";
#                             a list in one value with commas (CAPACITY_SCALES=0.5,1); only those settings (SHOP_SETTINGS of
#                             measure-lib.sh), anything else is refused (exit 2) before the cluster is touched. MEASURE_TIMEOUT
#                             holds the run of the profile and 1800 s more (setup, result), or the stage is refused: soak needs 9000
#   MEASURE_SHOP_K6_CPU=2     the CPU limit of the k6 container of the stage shop (a positive number or millicores such as 1500m)
#   MEASURE_SHOP_K6_MEMORY=3Gi   the memory limit of the same container (<number>Mi or <number>Gi); k6 holds about 9-13 MB per virtual
#                             user, so the profile overload and the high scales of capacity need more than 3Gi, and a generator killed
#                             by the OOM ends the measurement incomplete
#   The writes and the freshness (run by default) go through the panel as the test account test-admin: an initContainer of the Job
#                             logs it in (e2e/support/kc_login.py, the password PANEL_TEST_PASSWORD of the Secret shop-secrets by
#                             secretKeyRef, Keycloak at http://keycloak:8080 with the Host of its public address) into an emptyDir
#                             read by k6 (PANEL_TOKEN); the account must be enabled (make test-accounts ON=1, the window of the measurement)
#   MEASURE_SEED=<unix time>  the seed of the lists of addresses (baseline.py urls --seed; the stage unit uses MEASURE_SEED + 100000, so that
#                             its rows do not read the addresses the stage w1 warmed in the same call); the same seed gives the same addresses, which are then
#                             warm in Varnish from an earlier run, so repeat with a new seed unless the warm path is meant
#   LOAD_SEED=1               the seed of every draw of k6 (load/lib/random.js): the same seed and the same catalog give the same pool
#                             of the pages and the same requests. Each Job of k6 (the stages k6 and shop) first reads the pool with
#                             load/pool.js into /out/pool.json (POOL_FILE of the scripts; a million products of a bigger catalog)
#   RUN_SEED (a setting of the stage shop in MEASURE_SHOP_ENV, default: the start of the run in seconds)   the seed of the draws of the
#                             iterations only (load/lib/random.js): another RUN_SEED is another sample of the same distributions on the
#                             same ranking of the popularity (LOAD_SEED); it is in shop_env of run-parameters.txt, so the run can be
#                             repeated, and the warm-up before an acceptance run takes another one than the run itself
#   SHOP_LEVEL (a setting of the stage shop in MEASURE_SHOP_ENV, default ambitious)   the level of the goals the scale 1 of load/shop.js means
#                             (ambitious or basic: docs/features/performance-program/spec.md); recorded as shop_level in run-parameters.txt
#   MEASURE_STEP_SECONDS=60   the length of an open step
#   MEASURE_BURST=100         the addresses of a burst (W8)
#   MEASURE_LISTINGS=300 MEASURE_PRODUCTS=150   the size of the list of the single stage
#   MEASURE_TIMEOUT=7200      seconds to wait for the Job
#
# Refuses, without any change, while a Job other than the CronJobs order-expiry and sitemap-generate is active in the
# namespace (the generator, a reindex), while the diagnostic api-profiler has a replica, while the CronJob demo-traffic is not
# suspended (make demo-traffic ON=0), or when the Services cannot be read.
# Writes run-parameters.txt (revision, hashes of the tools, images, every variable and the seed) and, per stage, <stage>.urls.json
# (the list of addresses). The results are taken from the whole log of the Job, which the Job keeps in a file of its pod until
# it is copied (kubectl exec): kubectl logs keeps only the end of a log past the rotation of the kubelet (about 10 MB), so it is
# only the fallback. Exit code: 0 the measurement is complete, 1 it failed, was refused or is incomplete (a Job that failed
# or timed out, a crash of baseline.py or k6, no closing marker, an ordered stage without its whole result, the stage shop
# without W13; an expected end at saturation is not a failure), 2 wrong arguments.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../../.." && pwd)"
. "$here/tools.sh"
. "$here/shop-closed.sh"
. "$here/measure-lib.sh"

if [ -z "${MEASURE_OUT:-}" ]; then
  echo "measure: set MEASURE_OUT (an existing directory outside the repository)" >&2
  exit 2
fi
require_kubeconfig measure
[ -f "$repo/load/baseline.py" ] || { echo "measure: no $repo/load/baseline.py" >&2; exit 1; }
[ -d "$MEASURE_OUT" ] || { echo "measure: MEASURE_OUT is not a directory: $MEASURE_OUT" >&2; exit 2; }
case "$(cd "$MEASURE_OUT" && pwd)/" in
  "$repo"/*) echo "measure: MEASURE_OUT must be outside the repository" >&2; exit 2 ;;
esac
namespace="${KUBE_NAMESPACE:-shop}"
rates="${MEASURE_RATES:-2 5 10 20 40}"
listing_rates="${MEASURE_LISTING_RATES:-1 2 4 8 16}"
stages="${MEASURE_STAGES:-single open burst}"
k6_runs="${MEASURE_K6_RUNS:-read:home:10,category:20,product:35,search:25 product:product:100}"
k6_steps="${MEASURE_K6_STEPS:-8}"
k6_start="${MEASURE_K6_START:-10}"
k6_rate_step="${MEASURE_K6_RATE_STEP:-10}"
k6_step_seconds="${MEASURE_K6_STEP_SECONDS:-30}"
k6_max_vus="${MEASURE_K6_MAX_VUS:-300}"
has() { case " $stages " in *" $1 "*) return 0 ;; *) return 1 ;; esac; }
step="${MEASURE_STEP_SECONDS:-60}"
burst="${MEASURE_BURST:-100}"
w1_rate="${MEASURE_W1_RATE:-15}"
w1_samples="${MEASURE_W1_SAMPLES:-1000}"
unit_rate="${MEASURE_UNIT_RATE:-10}"
unit_seconds="${MEASURE_UNIT_SECONDS:-90}"
unit_rows="${MEASURE_UNIT_ROWS:-}"
unit_mix="${MEASURE_UNIT_PANEL_MIX:-}"
listings="${MEASURE_LISTINGS:-300}"
products="${MEASURE_PRODUCTS:-150}"
timeout="${MEASURE_TIMEOUT:-7200}"
for n in $step $burst $listings $products $timeout $k6_steps $k6_start $k6_rate_step $k6_step_seconds $k6_max_vus $w1_rate $w1_samples $unit_rate $unit_seconds; do
  case "$n" in "" | *[!0-9]* | 0*) echo "measure: not a positive number: $n" >&2; exit 2 ;; esac
done
shop_profile="${MEASURE_SHOP_PROFILE:-nominal}"
shop_env="${MEASURE_SHOP_ENV:-}"
shop_k6_cpu="${MEASURE_SHOP_K6_CPU:-2}"
shop_k6_memory="${MEASURE_SHOP_K6_MEMORY:-3Gi}"
for r in $rates $listing_rates; do
  case "$r" in "" | *[!0-9]* | 0*) echo "measure: a rate is not a positive number: $r" >&2; exit 2 ;; esac
done
# The longest run of a kind of the stage w1: its samples of both targets (the store page and the API call), each address once.
w1_seconds=$(((w1_samples * 2 + w1_rate - 1) / w1_rate))
if has w1 && [ $((w1_seconds * 9)) -ge "$timeout" ]; then
  echo "measure: the stage w1 needs up to $((w1_seconds * 9)) s (9 kinds, $w1_samples samples of each kind and target at $w1_rate/s), more than MEASURE_TIMEOUT ($timeout s)" >&2
  exit 2
fi
for row in $unit_rows; do
  case "$row" in
    idle | listing-miss | listing-hit | search-miss | search-hit | filter-miss | filter-hit | deep-miss | deep-hit | product-miss | product-hit | cart | checkout | panel) ;;
    *) echo "measure: an unknown row of MEASURE_UNIT_ROWS: $row (load/unit-cost.sh)" >&2; exit 2 ;;
  esac
done
if [ -n "$unit_mix" ] && [ ! -r "$unit_mix" ]; then
  echo "measure: MEASURE_UNIT_PANEL_MIX cannot be read: $unit_mix" >&2
  exit 2
fi
seed="${MEASURE_SEED:-$(date -u +%s)}"
case "$seed" in "" | *[!0-9]*) echo "measure: MEASURE_SEED is not a number: $seed" >&2; exit 2 ;; esac
# The stage unit draws its addresses with a seed of its own (the one of the others + 100000): with the same seed in one call its rows
# would read the addresses the stage w1 has just warmed in Varnish (listing-miss would have no misses).
unit_seed=$((seed + 100000))
load_seed="${LOAD_SEED:-1}"
case "$load_seed" in "" | *[!0-9]*) echo "measure: LOAD_SEED is not a number: $load_seed" >&2; exit 2 ;; esac
# Before anything is created in the cluster: only the scenarios that read (GET) may run, whatever the variable says.
if has k6; then k6_runs_valid "$k6_runs" || exit 2; fi
shop_token=0
if has shop; then
  case "$shop_profile" in nominal | capacity | overload | spike | soak) ;; *) echo "measure: an unknown MEASURE_SHOP_PROFILE: $shop_profile" >&2; exit 2 ;; esac
  shop_env_valid "$shop_env" || exit 2
  printf '%s' "$shop_k6_cpu" | grep -Eq '^([0-9]+m|[0-9]+(\.[0-9]+)?)$' || shop_k6_cpu_bad=1
  printf '%s' "$shop_k6_cpu" | grep -Eq '[1-9]' || shop_k6_cpu_bad=1
  [ -z "${shop_k6_cpu_bad:-}" ] ||
    { echo "measure: MEASURE_SHOP_K6_CPU is a positive number or millicores such as 1500m, got '$shop_k6_cpu'" >&2; exit 2; }
  printf '%s' "$shop_k6_memory" | grep -Eq '^[1-9][0-9]*(Mi|Gi)$' ||
    { echo "measure: MEASURE_SHOP_K6_MEMORY is <number>Mi or <number>Gi, got '$shop_k6_memory'" >&2; exit 2; }
  # The seed of the draws of the iterations (load/lib/random.js): the start of the run in seconds unless given, so that two runs do not
  # send the same addresses; it joins the settings of the stage, so the Job and run-parameters.txt carry it and the run can be repeated.
  case " $shop_env " in
    *" RUN_SEED="*) ;;
    *) shop_env="${shop_env:+$shop_env }RUN_SEED=$(date -u +%s)" ;;
  esac
  run_seed="${shop_env##*RUN_SEED=}"
  run_seed="${run_seed%% *}"
  case " $shop_env " in *" SHOP_LEVEL=basic "*) shop_level=basic ;; *) shop_level=ambitious ;; esac
  # The deadline of the Job and of the wait holds the run, its setup (up to 15 min), the wait for the API and the copy of the result.
  shop_need=$(($(shop_seconds "$shop_profile" "$shop_env") + 1800))
  [ "$timeout" -ge "$shop_need" ] || { echo "measure: the stage shop with the profile $shop_profile needs MEASURE_TIMEOUT of at least $shop_need s, got $timeout" >&2; exit 2; }
  if shop_writes_panel "$shop_env"; then
    shop_token=1
  fi
fi
if has shop || has w13; then
  # The profile the data was generated with (the count of the orders of W13): no default, the cluster may hold any of them.
  demo_profile="${MEASURE_DEMO_PROFILE:-}"
  case "$demo_profile" in "" | [!a-z]* | *[!a-z0-9-]*) echo "measure: the stages shop and w13 need MEASURE_DEMO_PROFILE, the profile of the demo data on the cluster (got '$demo_profile')" >&2; exit 2 ;; esac
  w13_wait="${MEASURE_W13_WAIT:-2400}"
  case "$w13_wait" in 0) ;; "" | *[!0-9]* | 0*) echo "measure: MEASURE_W13_WAIT is not a number of seconds: $w13_wait" >&2; exit 2 ;; esac
  [ "$w13_wait" -le "$timeout" ] || { echo "measure: MEASURE_W13_WAIT ($w13_wait s) is longer than MEASURE_TIMEOUT ($timeout s)" >&2; exit 2; }
  # After the stage shop: the scoped check (what that run changed, relying on the full one of the record); the stage w13 alone: the full one.
  if has shop; then w13_mode="${MEASURE_W13:-scoped}"; else w13_mode="${MEASURE_W13:-full}"; fi
  case "$w13_mode" in scoped | full) ;; *) echo "measure: MEASURE_W13 is not scoped or full: $w13_mode" >&2; exit 2 ;; esac
fi
job="perf-measure-$(date -u +%Y%m%d%H%M%S)"
config="$job-script"

active="$(active_jobs < /dev/null)" || { echo "measure: cannot read the Jobs of the namespace $namespace; nothing changed" >&2; exit 1; }
if [ -n "$active" ]; then
  echo "measure: Jobs are active in the namespace $namespace: $active; nothing changed" >&2
  exit 1
fi
# The diagnostic API takes no traffic of a measurement, but its profiles cost the same databases: no measurement while it runs.
profiler_replicas="$(kc get deployment api-profiler --ignore-not-found -o 'jsonpath={.spec.replicas}' < /dev/null)" ||
  { echo "measure: cannot read the Deployment api-profiler of the namespace $namespace; nothing changed" >&2; exit 1; }
if [ -n "$profiler_replicas" ] && [ "$profiler_replicas" != 0 ]; then
  echo "measure: the diagnostic api-profiler runs ($profiler_replicas replica): stop it first (make -C infra/k8s profiler ON=0); nothing changed" >&2
  exit 1
fi
# The demo traffic simulator writes orders and steps every five minutes: no measurement while it is not suspended.
demo_traffic="$(kc get cronjob demo-traffic --ignore-not-found -o 'jsonpath={.metadata.name}/{.spec.suspend}' < /dev/null)" ||
  { echo "measure: cannot read the CronJob demo-traffic of the namespace $namespace; nothing changed" >&2; exit 1; }
if [ -n "$demo_traffic" ] && [ "$demo_traffic" != demo-traffic/true ]; then
  echo "measure: the demo traffic simulator runs: suspend it first (make -C infra/k8s demo-traffic ON=0); nothing changed" >&2
  exit 1
fi
services="varnish store"
if has shop || has unit; then services="$services api keycloak"; fi
for svc in $services; do
  kc get service "$svc" > /dev/null < /dev/null || { echo "measure: no Service $svc in the namespace $namespace; nothing changed" >&2; exit 1; }
done
if has shop || has w13; then
  kc get cronjob order-expiry > /dev/null < /dev/null ||
    { echo "measure: no CronJob order-expiry in the namespace $namespace (the Job of W13 takes its image and environment); nothing changed" >&2; exit 1; }
fi
store_origin=
store_host=
if has shop || has unit; then
  store_origin="$(kc get deployment store -o 'jsonpath={.spec.template.spec.containers[0].env[?(@.name=="STORE_URL")].value}' < /dev/null)" ||
    { echo "measure: cannot read the Deployment store of the namespace $namespace; nothing changed" >&2; exit 1; }
  case "$store_origin" in
    "" | *[!A-Za-z0-9.:/_-]*) echo "measure: the Deployment store has no plain STORE_URL (the public address the BFF accepts as Origin): '$store_origin'; nothing changed" >&2; exit 1 ;;
    https://* | http://*) ;;
    *) echo "measure: STORE_URL of the Deployment store is no http(s) address: $store_origin; nothing changed" >&2; exit 1 ;;
  esac
  # The Host of the store requests, as the ingress sends it (Varnish hashes the URL alone, the store builds its addresses from the Host).
  store_host="${store_origin#*://}"
  store_host="${store_host%%/*}"
  if [ "$shop_token" = 1 ] || { has unit && [ -n "$unit_mix" ]; }; then
    # The public addresses of Keycloak and of the panel (the redirect of the client admin) for the login of the test account.
    api_env() { kc get deployment api -o "jsonpath={.spec.template.spec.containers[0].env[?(@.name==\"$1\")].value}" < /dev/null; }
    unreadable="measure: cannot read the Deployment api of the namespace $namespace; nothing changed"
    keycloak_public="$(api_env KEYCLOAK_PUBLIC_URL)" || { echo "$unreadable" >&2; exit 1; }
    admin_url="$(api_env ADMIN_URL)" || { echo "$unreadable" >&2; exit 1; }
    for url in "$keycloak_public" "$admin_url"; do
      case "$url" in
        http://* | https://*) case "$url" in *[!A-Za-z0-9.:/_-]*) url= ;; esac ;;
        *) url= ;;
      esac
      [ -n "$url" ] || { echo "measure: the Deployment api has no plain KEYCLOAK_PUBLIC_URL and ADMIN_URL (http(s) addresses); nothing changed" >&2; exit 1; }
    done
  fi
fi

echo "measure: in the namespace $namespace of the cluster of $KUBECONFIG:"
if has single || has open || has burst || has w1; then
  cat <<EOF
  - a Job $job runs load/baseline.py (GET only) against http://varnish (the pages and the API) inside the cluster;
  - stages ($stages): single ($listings listings, $products products, cold then warm), open at $rates req/s (product pages) and $listing_rates req/s (listings), $step s each, burst of $burst x 3, w1 at $w1_rate req/s, up to $w1_seconds s per kind;
EOF
else
  echo "  - stages ($stages)"
fi
if has shop || has w13; then
  echo "  - no configuration or resource limit changes (the data changes are listed below); the shop stays as it is (closed or open); the Jobs and their ConfigMaps are deleted at the end;"
else
  echo "  - no data, configuration or resource limit changes; the shop stays as it is (closed or open); the Job and its ConfigMap are deleted at the end;"
fi
echo "  - results in $MEASURE_OUT."
if has unit; then
  cat <<EOF
  - the stage unit: a Job $job-unit holds the clients; every path alone at $unit_rate views/s for $unit_seconds s, the counters of
    postgres-0, elasticsearch, redis, the API, Varnish and cAdvisor read by kubectl around each; it WRITES guest carts and orders;
EOF
fi
if has shop; then
  cat <<EOF
  - the stage shop: a Job $job-shop runs load/shop.js, profile $shop_profile${shop_env:+ ($shop_env)}, against http://varnish (the pages, with the Host $store_host as the ingress sends them) and http://store-checkout:3000 (Origin $store_origin),
    http://api and http://keycloak:8080; it WRITES guest orders, prices +1 gr and receipts of 1 unit (the staff member of the token);
    metrics to Grafana under testid=$job-shop;
EOF
fi
if has shop || has w13; then
  cat <<EOF
  - W13 in a Job $job-w13 (the image of the API), writing nothing but the record of the verification (demo_data_verification, one row): demo-data:verify (profile $demo_profile,
    the orders and the stock, $w13_mode, after up to $w13_wait s until no order of the scenario is new; it adds
    sequential reads of the tables of the orders, the payments and the stock to the load of the database: about 10 GB on the server profile) and app:messaging:check (no message in failed).
EOF
fi

k6_image=
if has k6 || has shop || has unit; then
  # shellcheck disable=SC2016 # the pattern is for sed, not for the shell
  k6_image="$(sed -n 's/^K6_IMAGE="${K6_IMAGE:-\(.*\)}"$/\1/p' "$repo/load/k6.sh")"
  [ -n "$k6_image" ] || { echo "measure: no K6_IMAGE in load/k6.sh" >&2; exit 1; }
fi
# The image of network_ready (below): the alpine of the chart.
alpine_image="$(sed -n 's/^  alpine: //p' "$repo/infra/k8s/charts/shop/values.yaml")"
[ -n "$alpine_image" ] || { echo "measure: no images.alpine in infra/k8s/charts/shop/values.yaml" >&2; exit 1; }
# What a repeat needs: the revision and hashes of the tools, the images, every variable and the seed (the lists of addresses are
# written per stage as <stage>.urls.json, the meta file of every run as <stage>.jsonl.meta.json).
params="$MEASURE_OUT/run-parameters.txt"
{
  echo "started=$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  echo "job=$job namespace=$namespace"
  echo "revision=$(git -C "$repo" rev-parse HEAD 2> /dev/null || echo unknown)"
  echo "dirty_tools=$(git -C "$repo" status --porcelain -- load infra/k8s/scripts 2> /dev/null | wc -l | tr -d ' ') (files of load/ or infra/k8s/scripts changed against the revision)"
  for f in load/baseline.py load/unit-cost.sh load/unit.js load/panel.js load/pool.js load/saturate.js load/shop.js load/lib/config.js load/lib/data.js load/lib/facets.js load/lib/mix.js load/lib/random.js infra/k8s/scripts/measure.sh infra/k8s/scripts/measure-lib.sh; do
    echo "sha1 $f=$(git -C "$repo" hash-object "$f" 2> /dev/null || echo unknown)"
  done
  echo "python_image=$PYTHON_IMAGE"
  echo "stages=$stages seed=$seed unit_seed=$unit_seed load_seed=$load_seed"
  echo "rates=$rates listing_rates=$listing_rates step_seconds=$step burst=$burst listings=$listings products=$products timeout=$timeout"
  echo "w1_rate=$w1_rate w1_samples=$w1_samples w1_seconds=$w1_seconds"
  if has unit; then echo "unit_rate=$unit_rate unit_seconds=$unit_seconds unit_rows=${unit_rows:-all} unit_panel_mix=${unit_mix:-none} store_origin=$store_origin"; fi
  echo "k6_runs=$k6_runs k6_steps=$k6_steps k6_start=$k6_start k6_rate_step=$k6_rate_step k6_step_seconds=$k6_step_seconds k6_max_vus=$k6_max_vus"
  if has k6 || has shop || has unit; then echo "k6_image=$k6_image"; fi
  if has shop; then echo "load_seed=$load_seed run_seed=$run_seed shop_level=$shop_level shop_k6_cpu=$shop_k6_cpu shop_k6_memory=$shop_k6_memory"; fi
  if has shop; then echo "shop_profile=$shop_profile shop_env=$shop_env store_origin=$store_origin token=$shop_token testid=$job-shop demo_profile=$demo_profile w13_wait=$w13_wait"; fi
  if has w13 && ! has shop; then echo "demo_profile=$demo_profile w13_wait=$w13_wait"; fi
  if has shop || has w13; then echo "w13_mode=$w13_mode"; fi
} > "$params"

cleanup() {
  status=$?
  trap '' HUP INT TERM
  trap - EXIT
  kc delete job "$job" "$job-k6" "$job-shop" "$job-w13" "$job-unit" --ignore-not-found --wait=false > /dev/null 2>&1 < /dev/null || true
  kc delete configmap "$config" "$config-k6" "$config-shop" "$config-unit" --ignore-not-found > /dev/null 2>&1 < /dev/null || true
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' HUP INT TERM

# The stages ordered of each Job (stages_problem: every one needs its whole result); hold: the seconds a Job keeps its pod
# for the copy of its log (hold_results), polled every 15 s by wait_job.
hold=600
expected=
expected_k6=
script="$MEASURE_OUT/measure-job.sh"
{
  echo 'set -u'
  echo '. /m/lib.sh'
  echo 'apk add --no-cache curl > /dev/null'
  echo 'B="python3 /m/baseline.py"; API=http://varnish; STORE=http://varnish'
  echo "mkdir -p /w; cd /w"
  # The output goes to the log (Loki) and whole to /w/measure.log, which the pod keeps until wait_job copied it.
  echo "stages() {"
  if has single; then
    expected="single"
    echo "echo '##BEGIN single'"
    echo "\$B urls \$API \$STORE single-urls.json --listings $listings --products $products --seed $seed || true"
    echo "need_file single single-urls.json"
    echo "echo '##URLS single'; cat single-urls.json 2>/dev/null; echo '##TXT single'"
    echo "\$B run single-urls.json single.jsonl --mode single; baseline_outcome single \$? single.jsonl.meta.json"
    echo "\$B report single.jsonl || true"
    echo "need_file single single.jsonl; echo '##META single'; cat single.jsonl.meta.json 2>/dev/null; echo; echo '##JSONL single'; cat single.jsonl 2>/dev/null; echo '##END single'"
  fi
  # The open steps run per group of kinds: the kinds that fail in every request would stop (20% failures) the steps of the others.
  if has open; then
    for group in product leaf,leaf_filter; do
      if [ "$group" = product ]; then group_rates="$rates"; per=1; else group_rates="$listing_rates"; per=3; fi
      for r in $group_rates; do
        count=$((r * step))
        name="open-${group%%,*}-$r"
        expected="$expected $name"
        echo "echo '##BEGIN $name'"
        echo "\$B urls \$API \$STORE $name-urls.json --listings $((count * per)) --products $count --seed $seed || true"
        echo "need_file $name $name-urls.json"
        echo "echo '##URLS $name'; cat $name-urls.json 2>/dev/null; echo '##TXT $name'"
        echo "\$B run $name-urls.json $name.jsonl --mode open --rate $r --duration $step --kinds $group; baseline_outcome $name \$? $name.jsonl.meta.json"
        echo "\$B report $name.jsonl || true"
        echo "need_file $name $name.jsonl; echo '##META $name'; cat $name.jsonl.meta.json 2>/dev/null; echo; echo '##JSONL $name'; cat $name.jsonl 2>/dev/null; echo '##END $name'"
      done
    done
  fi
  if has burst; then
    expected="$expected burst"
    echo "echo '##BEGIN burst'"
    echo "\$B urls \$API \$STORE burst-urls.json --listings $((burst * 3)) --products $((burst * 3)) --seed $seed || true"
    echo "need_file burst burst-urls.json"
    echo "echo '##URLS burst'; cat burst-urls.json 2>/dev/null; echo '##TXT burst'"
    echo "\$B run burst-urls.json burst.jsonl --mode burst --n $burst --rounds 3 --pause 90; baseline_outcome burst \$? burst.jsonl.meta.json"
    echo "\$B report burst.jsonl || true"
    echo "need_file burst burst.jsonl; echo '##META burst'; cat burst.jsonl.meta.json 2>/dev/null; echo; echo '##JSONL burst'; cat burst.jsonl 2>/dev/null; echo '##END burst'"
  fi
  # W1 per kind: one list of addresses (a longer one reads the phrases of more categories), then one open run per kind, each
  # address once (--fit: the home page and the departments have few addresses, so their run ends with the list).
  if has w1; then
    echo "\$B urls \$API \$STORE w1-urls.json --listings $((w1_samples * 9)) --products 1 --seed $seed || true"
    for kind in home home_deep department department_deep leaf leaf_filter phrase phrase_deep phrase_filter; do
      name="w1-$kind"
      expected="$expected $name"
      echo "echo '##BEGIN $name'"
      echo "need_file $name w1-urls.json"
      echo "echo '##URLS $name'; cat w1-urls.json 2>/dev/null; echo '##TXT $name'"
      echo "\$B run w1-urls.json $name.jsonl --mode open --rate $w1_rate --duration $w1_seconds --kinds $kind --fit; baseline_outcome $name \$? $name.jsonl.meta.json"
      echo "\$B report $name.jsonl || true"
      echo "need_file $name $name.jsonl; echo '##META $name'; cat $name.jsonl.meta.json 2>/dev/null; echo; echo '##JSONL $name'; cat $name.jsonl 2>/dev/null; echo '##END $name'"
    done
  fi
  echo "echo '##DONE'"
  echo "}"
  echo "stages 2>&1 | tee /w/measure.log"
  echo "hold_results /w $hold"
} > "$script"

# wait_job <job> <log name> <directory in the pod> "<stages>": waits for the Job, sampling the load of the node and pods every
# 15 s, and saves its whole log: once the stages are done (hold_results), it copies <directory>/measure.log from the pod and lets
# the pod end; when the copy cannot be made, it falls back to kubectl logs. The measurement is complete only when the Job
# succeeded, its log has the closing marker ##DONE and no ##FAILED line (log_problem) and every ordered stage has its whole
# result (stages_problem); a failed or timed out Job, a crash of baseline.py or k6 and a log cut short set failed_job. The end of
# a k6 ramp at saturation (exit 99) and baseline.py with failed requests (exit 1 with its meta file) are results, not failures.
wait_job() {
  waited=0
  outcome=
  copied=0
  while :; do
    state="$(kc get job "$1" -o jsonpath='{.status.succeeded}/{.status.failed}' 2> /dev/null < /dev/null || echo "?/?")"
    case "$state" in
      1/*) outcome=succeeded; break ;;
      */1 | */2) outcome=failed; break ;;
    esac
    [ "$waited" -lt "$timeout" ] || { outcome=timeout; break; }
    if [ "$copied" = 0 ] && kc exec "job/$1" -- test -e "$3/ready" > /dev/null 2>&1 < /dev/null \
      && kc exec "job/$1" -- cat "$3/measure.log" > "$MEASURE_OUT/$2.log" 2> /dev/null < /dev/null; then
      copied=1
      kc exec "job/$1" -- touch "$3/fetched" > /dev/null 2>&1 < /dev/null || true
      continue
    fi
    # The load of the node and of the pods, the Job of the measurement included (it takes part of the resources of the server).
    { date -u +%H:%M:%S; kc top pod --no-headers; kc top node --no-headers; } >> "$MEASURE_OUT/top.log" 2> /dev/null < /dev/null || true
    sleep 15
    waited=$((waited + 15))
  done
  if [ "$copied" = 0 ]; then
    echo "measure: the whole log of $1 could not be copied from its pod; kubectl logs keeps only the end of a long log" >&2
    kc logs "job/$1" > "$MEASURE_OUT/$2.log" 2>&1 < /dev/null || true
  fi
  # Every file of a stage is emptied at its ##BEGIN, so that a section without data never leaves the file of an earlier run
  # in MEASURE_OUT (stages_problem then sees an empty result). The output of the stages goes 2>&1 into the log, so the files
  # are printed with 2>/dev/null and a missing one is a ##FAILED line (need_file, k6_outcome), never data.
  awk -v out="$MEASURE_OUT" '
    /^##BEGIN / {
      stage = $2; ext = "txt"
      split("txt urls.json meta.json jsonl", exts, " ")
      for (i in exts) { printf "" > (out "/" stage "." exts[i]) }
      next
    }
    /^##URLS /   { ext = "urls.json"; next }
    /^##TXT /    { ext = "txt"; next }
    /^##META /   { ext = "meta.json"; next }
    /^##JSONL /  { ext = "jsonl"; next }
    /^##END /    { stage = ""; next }
    stage != ""  { print > (out "/" stage "." ext) }
  ' "$MEASURE_OUT/$2.log"
  if [ "$outcome" != succeeded ]; then
    echo "measure: the Job $1 ended as '$outcome', the measurement is incomplete (log: $MEASURE_OUT/$2.log)" >&2
    failed_job=1
  fi
  if problem="$(log_problem "$MEASURE_OUT/$2.log")"; then
    :
  else
    echo "measure: the measurement of $1 is incomplete: $problem (log: $MEASURE_OUT/$2.log)" >&2
    failed_job=1
  fi
  if problem="$(stages_problem "$MEASURE_OUT/$2.log" "$MEASURE_OUT" "$4")"; then
    :
  else
    echo "measure: the measurement of $1 is incomplete: $problem (log: $MEASURE_OUT/$2.log)" >&2
    failed_job=1
  fi
}
failed_job=0

# network_ready <host:port>...: the initContainers of a Job of the measurement (YAML, the indentation of a pod spec in the
# here-documents below). The Jobs run with the shop open or closed (their rows of network-policies.yaml let them reach store, varnish, api and
# keycloak, which default-deny shuts to a pod without a row until its address is known): the first connections of a new pod are refused for ~200 ms (issue #1081). So each Job starts with the
# initContainer network-ready of the chart (shop.networkReady): the same file in the same alpine image, for the Services it uses.
network_ready() {
  printf '      initContainers:\n        - name: network-ready\n          image: %s\n' "$alpine_image"
  printf '          command: [sh, -c]\n          args:\n            - |\n'
  sed 's/^/              /' "$repo/infra/k8s/charts/shop/files/scripts/network-ready.sh"
  printf '            - network-ready\n'
  printf '            - %s\n' "$@"
  printf '          resources:\n            requests: {cpu: 10m, memory: 32Mi}\n            limits: {memory: 128Mi}\n'
  printf '          securityContext: {allowPrivilegeEscalation: false, capabilities: {drop: [ALL]}}\n'
}

if has single || has open || has burst || has w1; then
  {
    printf 'apiVersion: v1\nkind: ConfigMap\nmetadata:\n  name: %s\ndata:\n  baseline.py: |\n' "$config"
    sed 's/^/    /' "$repo/load/baseline.py"
    printf '  run.sh: |\n'
    sed 's/^/    /' "$script"
    printf '  lib.sh: |\n'
    sed 's/^/    /' "$here/measure-lib.sh"
  } | kc apply -f - > /dev/null
  kc apply -f - > /dev/null <<EOF
apiVersion: batch/v1
kind: Job
metadata:
  name: $job
  labels: {app.kubernetes.io/name: perf-measure}
spec:
  backoffLimit: 0
  ttlSecondsAfterFinished: 86400
  activeDeadlineSeconds: $timeout
  template:
    metadata:
      labels: {app.kubernetes.io/name: perf-measure}
    spec:
      restartPolicy: Never
      # Root without capabilities: run.sh installs curl with apk.
      securityContext: {seccompProfile: {type: RuntimeDefault}}
$(network_ready store:3000 varnish:80)
      containers:
        - name: measure
          image: $PYTHON_IMAGE
          command: [sh, /m/run.sh]
          securityContext: {allowPrivilegeEscalation: false, capabilities: {drop: [ALL]}}
          resources:
            requests: {cpu: 250m, memory: 256Mi}
            limits: {memory: 1Gi}
          volumeMounts:
            - {name: m, mountPath: /m}
      volumes:
        - name: m
          configMap: {name: $config}
EOF
  echo "measure: Job $job started at $(date -u +%H:%M:%S) UTC"
  wait_job "$job" measure /w "$expected"
fi

if has k6; then
  k6_script="$MEASURE_OUT/measure-k6-job.sh"
  {
    echo '. /m/lib.sh'
    echo 'mkdir -p /tmp/r /tmp/l && cd /tmp/l && tar xzf /m/load.tgz && cd load'
    echo "stages() {"
    for run in $k6_runs; do
      name="${run%%:*}"
      mix="${run#*:}"
      expected_k6="$expected_k6 k6-$name"
      echo "echo '##BEGIN k6-$name'"
      echo "rm -f /out/ramp.json /out/steady-rate"
      # No pipe: the exit code of k6 is kept (a pipe into tail would hide it); the end of the output is printed afterwards. The pool
      # of the pages is read once, by the first run (its failure is the failure of that run).
      echo "{ [ -s /out/pool.json ] || STORE_URL=http://varnish API_URL=http://varnish LOAD_SEED=$load_seed k6 run --quiet pool.js > /tmp/k6.out 2>&1; } &&"
      echo "MIX='$mix' RAMP_START_RATE=$k6_start RAMP_RATE_STEP=$k6_rate_step RAMP_STEPS=$k6_steps RAMP_STEP_SECONDS=$k6_step_seconds RAMP_VUS=50 RAMP_MAX_VUS=$k6_max_vus \\"
      echo "  STORE_URL=http://varnish API_URL=http://varnish LOAD_SEED=$load_seed POOL_FILE=/out/pool.json k6 run --quiet saturate.js > /tmp/k6.out 2>&1"
      echo "rc=\$?; tail -n 60 /tmp/k6.out; k6_outcome $name \$rc /out/ramp.json"
      echo "echo '##JSONL k6-$name'; cat /out/ramp.json 2>/dev/null; echo; echo '##END k6-$name'"
    done
    echo "echo '##DONE'"
    echo "}"
    echo "stages 2>&1 | tee /tmp/r/measure.log"
    echo "hold_results /tmp/r $hold"
  } > "$k6_script"
  {
    printf 'apiVersion: v1\nkind: ConfigMap\nmetadata:\n  name: %s-k6\ndata:\n  run.sh: |\n' "$config"
    sed 's/^/    /' "$k6_script"
    printf '  lib.sh: |\n'
    sed 's/^/    /' "$here/measure-lib.sh"
    printf 'binaryData:\n  load.tgz: %s\n' "$(tar czf - -C "$repo" load/lib load/pool.js load/saturate.js | base64 | tr -d '\n')"
  } | kc apply -f - > /dev/null
  kc apply -f - > /dev/null <<EOF
apiVersion: batch/v1
kind: Job
metadata:
  name: $job-k6
  labels: {app.kubernetes.io/name: perf-measure}
spec:
  backoffLimit: 0
  ttlSecondsAfterFinished: 86400
  activeDeadlineSeconds: $timeout
  template:
    metadata:
      labels: {app.kubernetes.io/name: perf-measure}
    spec:
      restartPolicy: Never
$(network_ready store:3000 varnish:80)
      securityContext: {runAsNonRoot: true, runAsUser: 12345, runAsGroup: 12345, seccompProfile: {type: RuntimeDefault}}
      containers:
        - name: k6
          image: $k6_image
          command: [sh, /m/run.sh]
          resources:
            # The pool of a million products (load/pool.js, then a SharedArray) takes several hundred MiB next to the VUs.
            requests: {cpu: 500m, memory: 1Gi}
            limits: {cpu: "2", memory: 2Gi}
          securityContext: {allowPrivilegeEscalation: false, capabilities: {drop: [ALL]}}
          volumeMounts:
            - {name: m, mountPath: /m}
            - {name: out, mountPath: /out}
      volumes:
        - name: m
          configMap: {name: $config-k6}
        - name: out
          emptyDir: {}
EOF
  echo "measure: Job $job-k6 started at $(date -u +%H:%M:%S) UTC"
  wait_job "$job-k6" measure-k6 /tmp/r "$expected_k6"
fi

if has unit; then
  # The stage unit (the header): a Job of clients that only wait (py: Python and curl for baseline.py; k6: load/unit.js and
  # load/panel.js), one emptyDir /w shared as /out of k6; load/unit-cost.sh runs every row in it by kubectl exec and reads the
  # counters of the cluster around each row. The panel session (only with MEASURE_UNIT_PANEL_MIX) is logged in by an
  # initContainer like the one of the stage shop and stays in the pod.
  unit_login=
  if [ -n "$unit_mix" ]; then
    unit_login="
        - name: login
          image: $PYTHON_IMAGE
          command: [sh, -c]
          args:
            - python3 -I /m/kc_login.py staff --json --account test-admin --keycloak \"\$0\" --admin \"\$1\" --keycloak-via http://keycloak:8080 > /token/token.json && chmod 644 /token/token.json
            - $keycloak_public
            - $admin_url
          env:
            - {name: STAFF_PASSWORD, valueFrom: {secretKeyRef: {name: shop-secrets, key: PANEL_TEST_PASSWORD}}}
          resources:
            requests: {cpu: 50m, memory: 64Mi}
            limits: {memory: 128Mi}
          securityContext: {allowPrivilegeEscalation: false, capabilities: {drop: [ALL]}}
          volumeMounts:
            - {name: m, mountPath: /m}
            - {name: token, mountPath: /token}"
  fi
  {
    printf 'apiVersion: v1\nkind: ConfigMap\nmetadata:\n  name: %s-unit\ndata:\n  baseline.py: |\n' "$config"
    sed 's/^/    /' "$repo/load/baseline.py"
    printf '  kc_login.py: |\n'
    sed 's/^/    /' "$repo/e2e/support/kc_login.py"
    printf 'binaryData:\n  load.tgz: %s\n' "$(tar czf - -C "$repo" load/lib load/unit.js load/panel.js | base64 | tr -d '\n')"
  } | kc apply -f - > /dev/null
  kc apply -f - > /dev/null <<EOF
apiVersion: batch/v1
kind: Job
metadata:
  name: $job-unit
  labels: {app.kubernetes.io/name: perf-measure}
spec:
  backoffLimit: 0
  ttlSecondsAfterFinished: 86400
  activeDeadlineSeconds: $timeout
  template:
    metadata:
      labels: {app.kubernetes.io/name: perf-measure}
    spec:
      restartPolicy: Never
      enableServiceLinks: false
      automountServiceAccountToken: false
      # Root without capabilities in the container py: it installs curl with apk.
      securityContext: {seccompProfile: {type: RuntimeDefault}}
$(network_ready store:3000 store-checkout:3000 varnish:80 api:80 keycloak:8080)$unit_login
      containers:
        - name: py
          image: $PYTHON_IMAGE
          command: [sh, -c, 'apk add --no-cache curl > /dev/null && touch /w/.ready && exec sleep $timeout']
          resources:
            requests: {cpu: 250m, memory: 256Mi}
            limits: {memory: 1Gi}
          securityContext: {allowPrivilegeEscalation: false, capabilities: {drop: [ALL]}}
          volumeMounts:
            - {name: m, mountPath: /m}
            - {name: w, mountPath: /w}
        - name: k6
          image: $k6_image
          command: [sh, -c, 'mkdir -p /tmp/l && cd /tmp/l && tar xzf /m/load.tgz && exec sleep $timeout']
          env:
            - {name: HOME, value: /tmp}
          resources:
            requests: {cpu: 500m, memory: 512Mi}
            limits: {cpu: "2", memory: 2Gi}
          securityContext: {runAsNonRoot: true, runAsUser: 12345, runAsGroup: 12345, allowPrivilegeEscalation: false, capabilities: {drop: [ALL]}}
          volumeMounts:
            - {name: m, mountPath: /m}
            - {name: w, mountPath: /out}
            - {name: token, mountPath: /token}
      volumes:
        - name: m
          configMap: {name: $config-unit}
        - name: w
          emptyDir: {}
        - name: token
          emptyDir: {medium: Memory, sizeLimit: 1Mi}
EOF
  echo "measure: Job $job-unit started at $(date -u +%H:%M:%S) UTC"
  unit_pod=
  waited=0
  while [ "$waited" -lt 600 ]; do
    unit_pod="$(kc get pods -l "job-name=$job-unit" -o 'jsonpath={.items[0].metadata.name}' 2> /dev/null < /dev/null || true)"
    if [ -n "$unit_pod" ] && kc exec "$unit_pod" -c py -- test -e /w/.ready > /dev/null 2>&1 < /dev/null; then
      break
    fi
    unit_pod=
    sleep 5
    waited=$((waited + 5))
  done
  if [ -z "$unit_pod" ]; then
    echo "measure: the clients of the stage unit ($job-unit) were not ready within 600 s" >&2
    failed_job=1
  elif ! KUBE_NAMESPACE="$namespace" UNIT_BACKEND=cluster UNIT_POD="$unit_pod" UNIT_OUT="$MEASURE_OUT/unit" UNIT_RATE="$unit_rate" \
    UNIT_SECONDS="$unit_seconds" UNIT_ROWS="$unit_rows" UNIT_SEED="$unit_seed" UNIT_PANEL_MIX="$unit_mix" UNIT_STORE_ORIGIN="$store_origin" \
    sh "$repo/load/unit-cost.sh" < /dev/null; then
    echo "measure: the stage unit is incomplete (see above and $MEASURE_OUT/unit)" >&2
    failed_job=1
  fi
  kc delete job "$job-unit" --ignore-not-found --wait=false > /dev/null 2>&1 < /dev/null || true
fi

# varnish_counters <file>: MAIN.client_req, MAIN.cache_hit and MAIN.cache_miss of every Varnish pod (one line per counter and pod),
# the HTML cache of the pages that the stage shop now reads through (an unreadable counter leaves the file empty).
varnish_counters() {
  : > "$1"
  for pod in $(kc get pods -l app.kubernetes.io/name=varnish --field-selector=status.phase=Running -o 'jsonpath={range .items[*]}{.metadata.name}{"\n"}{end}' < /dev/null 2> /dev/null); do
    kc exec "$pod" -c varnish -- varnishstat -1 -f MAIN.client_req -f MAIN.cache_hit -f MAIN.cache_miss >> "$1" 2> /dev/null < /dev/null || true
  done
}

# varnish_hits <before> <after>: the requests, hits and misses of Varnish during the run (the sums of the pods), and the share of hits.
varnish_hits() {
  awk -v before="$1" '
    FILENAME == before { b[$1] += $2; nb++; next }
    { a[$1] += $2; na++ }
    END {
      req = a["MAIN.client_req"] - b["MAIN.client_req"]; hit = a["MAIN.cache_hit"] - b["MAIN.cache_hit"]; miss = a["MAIN.cache_miss"] - b["MAIN.cache_miss"]
      if (nb != na || req < 0 || hit < 0 || miss < 0) { print "varnish: the counters before and after do not match (a pod unread or restarted), the hits of the HTML cache are unknown"; exit }
      if (req <= 0) { print "varnish: no counters read (varnishstat), the share of hits of the HTML cache is unknown"; exit }
      printf "varnish during the run: client_req=%d cache_hit=%d cache_miss=%d hit_share_of_requests=%.1f%% (pages and API reads of the store together; pass and other requests are in client_req only)\n", req, hit, miss, 100 * hit / req
    }' "$1" "$2"
}

if has shop; then
  shop_script="$MEASURE_OUT/measure-shop-job.sh"
  # shellcheck disable=SC2016 # the single-quoted lines are the script of the Job, expanded there
  {
    echo '. /m/lib.sh'
    echo 'mkdir -p /tmp/r /tmp/l && cd /tmp/l && tar xzf /m/load.tgz && cd load'
    echo "stages() {"
    echo "echo '##BEGIN shop'"
    echo "rm -f /out/shop.json"
    # No pipe: the exit code of k6 is kept; its whole output follows (the pool, the setup, the timeouts of freshness, the summary).
    # The pool of the pages first (load/pool.js), with the settings of the Job (POOL_*); its failure is the failure of the stage.
    echo "k6 run --quiet pool.js > /tmp/k6.out 2>&1 &&"
    echo "  POOL_FILE=/out/pool.json k6 run --quiet --out experimental-prometheus-rw --tag testid=$job-shop shop.js >> /tmp/k6.out 2>&1"
    echo 'rc=$?; cat /tmp/k6.out; k6_outcome shop $rc /out/shop.json'
    echo "echo '##JSONL shop'; cat /out/shop.json 2>/dev/null; echo; echo '##END shop'"
    echo "echo '##DONE'"
    echo "}"
    echo "stages 2>&1 | tee /tmp/r/measure.log"
    echo "hold_results /tmp/r $hold"
  } > "$shop_script"
  token_env=
  login=
  if [ "$shop_token" = 1 ]; then
    # The panel session of the run: the initContainer login writes it to the emptyDir token, k6 reads it (lib/admin.js). The password
    # reaches only that container, by secretKeyRef; the session never leaves the pod.
    token_env="
            - {name: PANEL_TOKEN, value: /token/token.json}"
    login="
        - name: login
          image: $PYTHON_IMAGE
          command: [sh, -c]
          args:
            - python3 -I /m/kc_login.py staff --json --account test-admin --keycloak \"\$0\" --admin \"\$1\" --keycloak-via http://keycloak:8080 > /token/token.json
            - $keycloak_public
            - $admin_url
          env:
            - {name: STAFF_PASSWORD, valueFrom: {secretKeyRef: {name: shop-secrets, key: PANEL_TEST_PASSWORD}}}
          resources:
            requests: {cpu: 50m, memory: 64Mi}
            limits: {memory: 128Mi}
          securityContext: {allowPrivilegeEscalation: false, capabilities: {drop: [ALL]}}
          volumeMounts:
            - {name: m, mountPath: /m}
            - {name: token, mountPath: /token}"
  fi
  {
    printf 'apiVersion: v1\nkind: ConfigMap\nmetadata:\n  name: %s-shop\ndata:\n  run.sh: |\n' "$config"
    sed 's/^/    /' "$shop_script"
    printf '  lib.sh: |\n'
    sed 's/^/    /' "$here/measure-lib.sh"
    printf '  kc_login.py: |\n'
    sed 's/^/    /' "$repo/e2e/support/kc_login.py"
    printf 'binaryData:\n  load.tgz: %s\n' "$(tar czf - -C "$repo" load/lib load/pool.js load/shop.js | base64 | tr -d '\n')"
  } | kc apply -f - > /dev/null
  extra_env=
  for setting in $shop_env; do
    extra_env="$extra_env
            - {name: ${setting%%=*}, value: \"${setting#*=}\"}"
  done
  kc apply -f - > /dev/null <<EOF
apiVersion: batch/v1
kind: Job
metadata:
  name: $job-shop
  labels: {app.kubernetes.io/name: perf-measure}
spec:
  backoffLimit: 0
  ttlSecondsAfterFinished: 86400
  activeDeadlineSeconds: $timeout
  template:
    metadata:
      labels: {app.kubernetes.io/name: perf-measure}
    spec:
      restartPolicy: Never
      enableServiceLinks: false
      automountServiceAccountToken: false
$(network_ready varnish:80 store-checkout:3000 api:80 keycloak:8080)$login
      securityContext: {runAsNonRoot: true, runAsUser: 12345, runAsGroup: 12345, seccompProfile: {type: RuntimeDefault}}
      containers:
        - name: k6
          image: $k6_image
          command: [sh, /m/run.sh]
          env:
            - {name: STORE_URL, value: "http://varnish"}
            - {name: STORE_HOST, value: "$store_host"}
            - {name: CHECKOUT_URL, value: "http://store-checkout:3000"}
            - {name: STORE_ORIGIN, value: "$store_origin"}
            - {name: API_URL, value: "http://api"}
            - {name: KEYCLOAK_URL, value: "http://keycloak:8080"}
            - {name: SHOP_PROFILE, value: "$shop_profile"}
            - {name: SHOP_RESULT, value: /out/shop.json}
            - {name: LOAD_SEED, value: "$load_seed"}
            - {name: HOME, value: /tmp}
            - {name: K6_PROMETHEUS_RW_SERVER_URL, value: "http://monitoring-alloy.monitoring.svc.cluster.local:9091/api/v1/metrics/write"}
            - {name: K6_PROMETHEUS_RW_TREND_STATS, value: "p(50),p(95),p(99),max"}$token_env$extra_env
          resources:
            requests: {cpu: "1", memory: 1Gi}
            limits: {cpu: "$shop_k6_cpu", memory: $shop_k6_memory}
          securityContext: {allowPrivilegeEscalation: false, capabilities: {drop: [ALL]}}
          volumeMounts:
            - {name: m, mountPath: /m}
            - {name: out, mountPath: /out}
            - {name: token, mountPath: /token}
      volumes:
        - name: m
          configMap: {name: $config-shop}
        - name: out
          emptyDir: {}
        - name: token
          emptyDir: {medium: Memory, sizeLimit: 1Mi}
EOF
  echo "measure: Job $job-shop started at $(date -u +%H:%M:%S) UTC"
  varnish_counters "$MEASURE_OUT/shop-varnish-before.txt"
  wait_job "$job-shop" measure-shop /tmp/r shop
  varnish_counters "$MEASURE_OUT/shop-varnish-after.txt"
  varnish_hits "$MEASURE_OUT/shop-varnish-before.txt" "$MEASURE_OUT/shop-varnish-after.txt" > "$MEASURE_OUT/shop-varnish.txt"
  cat "$MEASURE_OUT/shop-varnish.txt"
fi

if has shop || has w13; then
  # W13 (the header). A Job of the stage that did not succeed may still be writing (a timeout leaves its pod running): it is
  # deleted and its pod gone first, or nothing is checked.
  w13="$MEASURE_OUT/w13.txt"
  : > "$w13"
  w13_problem=
  # The image, the environment and the wait for Postgres of the CronJob order-expiry (a JSON list is a YAML flow sequence).
  spec='{.spec.jobTemplate.spec.template.spec'
  if [ "${outcome:-succeeded}" != succeeded ] &&
    ! kc delete job "$job-shop" --ignore-not-found --cascade=foreground --wait=true --timeout=300s > /dev/null 2>&1 < /dev/null; then
    w13_problem="the Job $job-shop (${outcome:-succeeded}) could not be deleted, it may still write"
  elif ! { w13_image="$(kc get cronjob order-expiry -o "jsonpath=$spec.containers[0].image}" < /dev/null)" && [ -n "$w13_image" ] &&
    w13_env="$(kc get cronjob order-expiry -o "jsonpath=$spec.containers[0].env}" < /dev/null)" &&
    w13_env_from="$(kc get cronjob order-expiry -o "jsonpath=$spec.containers[0].envFrom}" < /dev/null)" &&
    w13_init="$(kc get cronjob order-expiry -o "jsonpath=$spec.initContainers}" < /dev/null)"; }; then
    w13_problem="the CronJob order-expiry could not be read"
  else
    # The wait of the script ends before the deadline of the Job, so that the pod and its log are still there.
    w13_deadline=$((w13_wait + timeout))
    w13_flag=
    [ "$w13_mode" != scoped ] || w13_flag=" --scoped"
    if ! kc apply -f - > /dev/null 2>&1 <<EOF
apiVersion: batch/v1
kind: Job
metadata:
  name: $job-w13
  labels: {app.kubernetes.io/name: perf-measure-w13}
spec:
  backoffLimit: 0
  ttlSecondsAfterFinished: 86400
  activeDeadlineSeconds: $((w13_deadline + 600))
  template:
    metadata:
      labels: {app.kubernetes.io/name: perf-measure-w13}
    spec:
      restartPolicy: Never
      enableServiceLinks: false
      automountServiceAccountToken: false
      securityContext: {runAsNonRoot: true, runAsUser: 33, runAsGroup: 33, seccompProfile: {type: RuntimeDefault}}
      initContainers: ${w13_init:-[]}
      containers:
        - name: w13
          image: "$w13_image"
          command: [sh, -c, 'bin/console demo-data:verify --demo-profile=$demo_profile --only-orders --wait-load-orders=$w13_wait$w13_flag; echo "##VERIFY exit=\$?"; bin/console app:messaging:check; echo "##MESSAGES exit=\$?"']
          env: ${w13_env:-[]}
          envFrom: ${w13_env_from:-[]}
          resources:
            requests: {cpu: 250m, memory: 256Mi}
            limits: {memory: 1Gi}
          securityContext: {allowPrivilegeEscalation: false, capabilities: {drop: [ALL]}}
EOF
    then
      w13_problem="the Job $job-w13 could not be created"
    else
      echo "measure: Job $job-w13 (W13 $w13_mode: demo-data:verify, up to $w13_wait s for the orders of the scenario, then app:messaging:check) started at $(date -u +%H:%M:%S) UTC"
      waited=0
      while :; do
        state="$(kc get job "$job-w13" -o jsonpath='{.status.succeeded}/{.status.failed}' 2> /dev/null < /dev/null || echo "?/?")"
        case "$state" in 1/* | */1) break ;; esac
        [ "$waited" -lt "$w13_deadline" ] || break
        sleep 15
        waited=$((waited + 15))
      done
      kc logs "job/$job-w13" -c w13 > "$w13" 2> /dev/null < /dev/null || w13_problem="the log of the Job $job-w13 could not be read"
      case "$state" in
        1/*) ;;
        */1) w13_problem="${w13_problem:+$w13_problem; }the Job $job-w13 ended as failed" ;;
        *) w13_problem="${w13_problem:+$w13_problem; }the Job $job-w13 did not end within $w13_deadline s" ;;
      esac
      verify_rc="$(sed -n 's/^##VERIFY exit=\([0-9]*\)$/\1/p' "$w13")"
      messages_rc="$(sed -n 's/^##MESSAGES exit=\([0-9]*\)$/\1/p' "$w13")"
      [ "$verify_rc" = 0 ] || w13_problem="${w13_problem:+$w13_problem; }demo-data:verify exit ${verify_rc:-none}"
      # Exit 1 is also a queue that stands; W13 needs only the line of failed.
      case "$messages_rc" in
        0 | 1) grep -qx 'failed: 0' "$w13" || w13_problem="${w13_problem:+$w13_problem; }app:messaging:check: no line 'failed: 0'" ;;
        *) w13_problem="${w13_problem:+$w13_problem; }app:messaging:check exit ${messages_rc:-none}" ;;
      esac
    fi
  fi
  if [ -z "$w13_problem" ]; then
    echo "w13=passed (not checked: the search index against the database, duplicate payments)" >> "$params"
    echo "measure: W13 passed, without the search index and duplicate payments ($w13)"
  else
    echo "w13=failed ($w13_problem)" >> "$params"
    echo "measure: the measurement is without W13: $w13_problem (see $w13)" >&2
    failed_job=1
  fi
fi

[ "$failed_job" = 0 ] || exit 1
echo "measure: done; results in $MEASURE_OUT"
