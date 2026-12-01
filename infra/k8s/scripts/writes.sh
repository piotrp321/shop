#!/bin/sh
# The writes on the deployed shop from Jobs inside the cluster, with the shop closed (docs/features/perf-writes/spec.md):
#   make -C infra/k8s writes WRITES_PART=z2|z1 KUBE_DIR=<directory> WRITES_OUT=<directory outside the repository> ...
#   make -C infra/k8s writes-restore WRITES_INITIAL=<initial.json> KUBE_DIR=<directory> WRITES_OUT=<directory>   (WRITES_PART=restore)
# Only after the consent of the user in the conversation that names the operation (Z1, Z2 or the restore), the host and the scope
# (rates, durations, variants); a consent for Z2 is not one for Z1 and the other way round.
#
# The k6 Jobs are made from the template of the CronJob load (its image, resources, init container that waits for the API and the
# origin of the store) and get the scripts of load/ of this revision in a ConfigMap (D6); the check of the orders (Z1) is a Job from
# the template of the CronJob demo-data with only its command replaced (bin/console demo-data:verify, writes_check.py verify-job);
# the queues are read by Jobs of the CronJob queue-check (app:messaging:check). Every request goes to the Services of the namespace
# (http://api, http://store:3000, http://keycloak:8080), so the shop stays closed (R1). Nothing existing is scaled, patched or
# edited (R2): the target creates only its Jobs and ConfigMaps (deleted at the end) and deletes the Secret perf-writes-token.
#
# z2      price changes and stock receipts through the API of the panel (load/writes.js), with the token of make writes-token (the
#         Secret perf-writes-token, at most 5 minutes old; it is deleted on every refusal, once the pod runs, and at the end: R3).
#         One pod: writes-snapshot.js writes the initial values of the sample, the target copies them to WRITES_OUT/initial.json and
#         checks them (JSON, variants, sha256 against the file of the pod) and only then lets the pod write (R4); writes.js with
#         WRITE_SNAPSHOT, WRITE_RESTORE and WRITE_LOGOUT checks the initial values, writes, sets every variant back and checks the
#         database and the index (R5-R8), and logs the session out. A restore that is not complete ends with exit 1 and says how to
#         resume it (make writes-token, then make writes-restore).
#         WRITE_RATE (required), and when set: WRITE_SECONDS WRITE_SAMPLE WRITE_UNSTOCKED_SHARE WRITE_PRICE_PROBES WRITE_PRICE_SHARE
#         WRITE_MAX_IN_FLIGHT WRITE_DISCOVER_PRODUCTS FRESHNESS_POLL_MS FRESHNESS_TIMEOUT_SECONDS CHECK_TIMEOUT_SECONDS
#         CHECK_POLL_SECONDS WRITE_TIMEOUT_SECONDS WRITE_SEND_TOLERANCE_MS WRITE_STALL_TOLERANCE_MS (the header of load/writes.js)
#         writes-snapshot.js hands the refresh token it renewed to writes.js inside the pod (/w/refresh, never copied out): the token
#         of the Secret expires 15 min after it was made, the session renewed by the snapshot lives on (8 h at most).
#         READS_RATE (when set): reads of the store beside the writes, steady.js at READS_RATE iterations per second with only the read
#         kinds of READS_MIX (home:10,category:35,product:35,search:20, no checkout), from READS_BEFORE (120) s before the first write
#         to READS_AFTER (120) s after the last answer; reads-windows.json splits them into before, during and after the writes
#         (writes_check.py reads). While the pod runs, kubectl top of the pods and nodes (top.log, every 15 s) and messenger:stats in
#         worker-commands (queues.log, every 30 s) are sampled.
# restore writes-restore.js from WRITES_INITIAL (the initial.json of a run of z2) with a new token: repeatable (R7).
#         CHECK_TIMEOUT_SECONDS, CHECK_POLL_SECONDS when set
# z1      guest orders through the BFF of the store (load/steady.js with LOG_ORDERED=1), no token: refused without any change unless
#         every Deployment and CronJob with the image of the API sends mail to the Mailpit of the cluster and pays through the
#         simulator in the API (R9, writes_check.py identities). Before: app:messaging:check and demo-data:verify --no-accounts --only-orders
#         --load-orders (the point of reference); after the run the same check waits until no order of the run is new (the expiry
#         of the unpaid orders, at most WRITES_EXPIRY_WAIT), then app:messaging:check and load/index-check.js for the ordered
#         products (R10, R11). The result is the violations that are new against the point of reference (violations-new.txt).
#         STEADY_RATE and CHECKOUT_VUS (required), STEADY_SECONDS (300), and when set: STEADY_VUS STEADY_MAX_VUS
#         CHECKOUT_THINK_SECONDS; WRITES_EXPIRY_WAIT (2700), WRITES_VERIFY_TIMEOUT (3600: the time limit of one demo-data:verify),
#         CHECK_TIMEOUT_SECONDS (300, of the index check)
#
#   KUBE_DIR (required)       the directory with the kubeconfig (file 'config') of the cluster; KUBE_NETWORK, KUBE_NAMESPACE=shop
#   WRITES_AUTH (token)       z2 and restore: token, the Secret of make writes-token (the owner's login); account, a temporary client
#                             perf-writes with a service account (role admin) that the target creates in the realm backoffice after the
#                             word tak and the check of the queues and deletes at the end (writes-account.sh), so nobody logs in; its
#                             client secret goes from Keycloak into the Secret and to the pod as ADMIN_CLIENT_SECRET, never out
#   WRITES_OUT (required)     an existing directory outside the repository for the results
#   WRITES_PERMIT_WAIT (300)  how long the pod of z2 waits for the copy of the initial values before it ends without a write
#   WRITES_POLL (5)           seconds between two readings of a Job
#
# The time limit of the k6 Job of z2 and restore (its activeDeadlineSeconds and how long the target waits for it) is the sum of the
# bounds of every stage of its pod, from the settings and the defaults of the k6 scripts, so that it never cuts a run, above all its
# restore, short. An interrupt (Ctrl-C) after the permit of z2 leaves the Job of the writes running, as its pod sets the sample back
# itself, and says how to check or resume the restore.
#
# Refuses, without any change but the deletion of the Secret, while a Job other than the CronJobs of the short checks is active in the
# namespace or the queues are not healthy before the run, and asks for the word tak after the scope (R12). Writes run-parameters.txt
# (revision, hashes of the scripts, images, every setting; never the token), the whole log of every Job and the results (R13).
# Exit code: 0 the run and every check passed; 1 refused, failed, or a check did not pass (the reasons at the end); 2 wrong arguments.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../../.." && pwd)"
. "$here/tools.sh"
. "$here/kube-jobs.sh"
. "$here/shop-closed.sh"
. "$here/measure-lib.sh"
. "$here/writes-lib.sh"
. "$here/writes-account.sh"

KUBE_NETWORK="${KUBE_NETWORK:-host}"
namespace="${KUBE_NAMESPACE:-shop}"
part="${WRITES_PART:-}"
secret=perf-writes-token
uses_token() { [ "$part" = z2 ] || [ "$part" = restore ]; }
delete_secret() { kc delete secret "$secret" --ignore-not-found > /dev/null 2>&1 < /dev/null || true; }
# Every refusal of z2 and restore deletes the Secret, also one for wrong arguments (R3); the cleanup of a run replaces this trap.
trap 'status=$?; if uses_token && [ -f "${KUBE_DIR:-/nonexistent}/config" ]; then delete_secret; fi; exit "$status"' EXIT
# An interrupt (also at the question for tak) leaves through the trap of the exit.
trap 'exit 130' HUP INT TERM

usage() {
  echo "writes: $1" >&2
  exit 2
}

case "$part" in z1 | z2 | restore) ;; *) usage "WRITES_PART is z1, z2 or restore, got '$part'" ;; esac
auth="${WRITES_AUTH:-token}"
case "$auth" in token | account) ;; *) usage "WRITES_AUTH is token or account, got '$auth'" ;; esac
token_mode=refresh
[ "$auth" = token ] || token_mode=account
[ -n "${KUBE_DIR:-}" ] && [ -n "${WRITES_OUT:-}" ] ||
  usage "set KUBE_DIR (the kubeconfig of the cluster) and WRITES_OUT (an existing directory outside the repository)"
[ -f "$KUBE_DIR/config" ] || { echo "writes: no kubeconfig at $KUBE_DIR/config" >&2; exit 1; }
[ -d "$WRITES_OUT" ] || usage "WRITES_OUT is not a directory: $WRITES_OUT"
out="$(cd "$WRITES_OUT" && pwd)"
case "$out/" in "$repo"/*) usage "WRITES_OUT must be outside the repository" ;; esac

whole() { case "$2" in "" | *[!0-9]* | 0[0-9]*) usage "$1 must be a whole number, got '$2'" ;; esac; }
decimal() { case "$2" in "" | *[!0-9.]* | *.*.* | .* | *.) usage "$1 must be a number, got '$2'" ;; esac; }
poll="${WRITES_POLL:-5}"
permit_wait="${WRITES_PERMIT_WAIT:-300}"
for setting in poll permit_wait; do eval "whole $setting \"\$$setting\""; done
[ "$poll" -gt 0 ] || usage "WRITES_POLL must be above 0"
# The k6 settings, numbers only, so that a value can be written into the script of the pod as it is.
settings=""
add_setting() {
  value="$(printenv "$1" || true)"
  [ -n "$value" ] || return 0
  decimal "$1" "$value"
  settings="$settings $1=$value"
}
case "$part" in
  z2)
    decimal WRITE_RATE "${WRITE_RATE:-}"
    for name in WRITE_RATE WRITE_SECONDS WRITE_SAMPLE WRITE_UNSTOCKED_SHARE WRITE_PRICE_PROBES WRITE_PRICE_SHARE WRITE_MAX_IN_FLIGHT \
      WRITE_DISCOVER_PRODUCTS FRESHNESS_POLL_MS FRESHNESS_TIMEOUT_SECONDS CHECK_TIMEOUT_SECONDS CHECK_POLL_SECONDS \
      WRITE_TIMEOUT_SECONDS WRITE_SEND_TOLERANCE_MS WRITE_STALL_TOLERANCE_MS; do add_setting "$name"; done
    reads_rate="${READS_RATE:-}"
    if [ -n "$reads_rate" ]; then
      decimal READS_RATE "$reads_rate"
      reads_before="${READS_BEFORE:-120}"
      reads_after="${READS_AFTER:-120}"
      reads_mix="${READS_MIX:-home:10,category:35,product:35,search:20}"
      for setting in reads_before reads_after; do eval "whole $setting \"\$$setting\""; done
      # The renewed token of the snapshot waits through the permit and READS_BEFORE: past the idle time of the realm backoffice
      # (900 s) writes.js could not log in and the run would be lost.
      [ "$reads_before" -le 300 ] || usage "READS_BEFORE is at most 300 s (the token of the snapshot idles out after 900 s), not $reads_before"
      # The read kinds only (measure-lib.sh): a cart or a checkout would write to the shop.
      problem="$(k6_runs_valid "reads:$reads_mix" 2>&1)" || usage "READS_MIX: ${problem#measure: }"
    fi
    ;;
  restore)
    [ -n "${WRITES_INITIAL:-}" ] || usage "set WRITES_INITIAL to the initial.json of the run of z2 to restore"
    [ -s "$WRITES_INITIAL" ] || usage "no initial values at $WRITES_INITIAL"
    initial_summary="$(py scripts/writes_check.py snapshot < "$WRITES_INITIAL")" || usage "WRITES_INITIAL cannot be restored from"
    for name in CHECK_TIMEOUT_SECONDS CHECK_POLL_SECONDS; do add_setting "$name"; done
    ;;
  z1)
    decimal STEADY_RATE "${STEADY_RATE:-}"
    whole CHECKOUT_VUS "${CHECKOUT_VUS:-}"
    for name in STEADY_RATE CHECKOUT_VUS STEADY_SECONDS STEADY_VUS STEADY_MAX_VUS CHECKOUT_THINK_SECONDS; do add_setting "$name"; done
    steady_seconds="${STEADY_SECONDS:-300}"
    expiry_wait="${WRITES_EXPIRY_WAIT:-2700}"
    verify_timeout="${WRITES_VERIFY_TIMEOUT:-3600}"
    check_timeout="${CHECK_TIMEOUT_SECONDS:-300}"
    for setting in steady_seconds expiry_wait verify_timeout check_timeout; do eval "whole $setting \"\$$setting\""; done
    ;;
esac

# The time limit of the k6 Job of z2 and restore: the start (300: the init container waits for the API), the setup and maxDuration
# of every k6 run of the pod with the defaults of its script (writes-snapshot.js: setup 15 min and 1 min; writes.js: setup 10 min
# and seconds + freshness + write timeout + check + 300 + the restore of lib/restore.js, check + 30 a variant; writes-restore.js:
# the setup of k6, 60, and the restore + 120), the wait for the permit (z2) and hold_results (600). tests/test_writes.py keeps the
# defaults equal to those of the scripts.
setting_or() { so_value="$(printenv "$1" || true)"; echo "${so_value:-$2}"; }
case "$part" in
  z2)
    timeout="$(awk -v s="$(setting_or WRITE_SECONDS 60)" -v f="$(setting_or FRESHNESS_TIMEOUT_SECONDS 120)" \
      -v w="$(setting_or WRITE_TIMEOUT_SECONDS 60)" -v c="$(setting_or CHECK_TIMEOUT_SECONDS 120)" -v n="$(setting_or WRITE_SAMPLE 40)" \
      -v p="$permit_wait" 'function up(x) { return x == int(x) ? x : int(x) + 1 }
      BEGIN { w = w < 1 ? 1 : w; printf "%d", 300 + 1800 + 60 + p + 600 + up(s) + up(f) + up(w) + up(c) + 300 + up(c) + 30 * int(n) + 600 }')"
    # The reads beside the writes: their setup (setupTimeout of lib/http.js), the time before and after the writes, their stop.
    [ -z "${reads_rate:-}" ] || timeout=$((timeout + 300 + reads_before + reads_after + 60))
    ;;
  restore)
    timeout="$(awk -v c="$(setting_or CHECK_TIMEOUT_SECONDS 120)" -v n="${initial_summary%% *}" 'function up(x) { return x == int(x) ? x : int(x) + 1 }
      BEGIN { printf "%d", 300 + 60 + up(c) + 30 * n + 120 + 600 }')"
    ;;
  *) timeout=0 ;;
esac

stamp="$(date -u +%Y%m%d%H%M%S)"
run="perf-writes-$part-$stamp"
token_max_age=300
objects=""
failures=""
fail_with() { failures="$failures
  - $1"; }

# A refusal writes nothing; the trap of the exit deletes the Secret.
refuse() {
  echo "writes: $1; nothing written${2:+ ($2)}" >&2
  exit 1
}

# token_problem: why the Secret cannot be used (none, empty, older than token_max_age), or nothing. Reads only its time and the
# length of its value, never the value.
token_problem() {
  tp_info="$(kc get secret "$secret" -o go-template='{{.metadata.creationTimestamp}} {{len (index .data "refresh")}}' 2> /dev/null < /dev/null)" ||
    { echo "there is no Secret $secret with a refresh token (make -C infra/k8s writes-token, run by the owner)"; return 0; }
  # shellcheck disable=SC2086 # the time and the length, two words
  set -- $tp_info
  case "${2:-0}" in "" | 0 | *[!0-9]*) echo "the Secret $secret is empty"; return 0 ;; esac
  tp_age="$(py scripts/writes_check.py age "$1" < /dev/null)" || { echo "the time of the Secret $secret cannot be read"; return 0; }
  [ "$tp_age" -le "$token_max_age" ] || echo "the Secret $secret is $tp_age s old, more than $token_max_age s (the refresh token lives 15 min)"
}

if uses_token && [ "$auth" = token ]; then
  problem="$(token_problem)"
  [ -z "$problem" ] || refuse "$problem" "a new token: make -C infra/k8s writes-token"
fi
if [ "$part" = z1 ]; then
  problems="$(kc get deployments,cronjobs -o json < /dev/null | py scripts/writes_check.py identities)" ||
    refuse "not every Deployment and CronJob with the image of the API uses the test identities (R9)" "$(printf '%s' "$problems" | tr '\n' ';')"
fi
active="$(active_jobs < /dev/null)" || refuse "cannot read the Jobs of the namespace $namespace"
[ -z "$active" ] || refuse "Jobs are active in the namespace $namespace: $active"

templates="load and queue-check"
[ "$part" != z1 ] || templates="load, queue-check and demo-data"
case "$part" in
  z2) scope="Z2: price changes and stock receipts through the API of the panel at ${WRITE_RATE} writes/s (settings:$settings), on a sample whose initial values are copied to $out/initial.json first; every variant set back and checked in PostgreSQL and Elasticsearch at the end; the session logged out" ;;
  restore) scope="restore of the Z2 run from $WRITES_INITIAL (${initial_summary%% *} variants, sha256 ${initial_summary#* }): prices and physical stock set back, then checked in PostgreSQL and Elasticsearch; the session logged out" ;;
  z1) scope="Z1: guest orders (load-<n>@example.com, demo delivery, payment only started in the simulator, mail to the Mailpit of the cluster) by steady.js (settings:$settings) for $steady_seconds s; then a wait of at most $expiry_wait s for the expiry of the unpaid orders; demo-data:verify before and after, app:messaging:check before and after, the index check of the ordered products; the orders stay in the demo data" ;;
esac
cat <<EOF
writes: in the namespace $namespace of the cluster of $KUBE_DIR/config:
  - $scope;
  - Jobs from the templates of the CronJobs $templates with only their commands replaced, every address inside the cluster; the shop stays closed;
  - no resource, time limit or replica changes; the Jobs and ConfigMaps of the run are deleted at the end;
  - results in $out.
EOF
printf 'writes: type tak to go on: '
answer=""
read -r answer || true
[ "$answer" = tak ] || refuse "not confirmed"

staging="$(mktemp -d)"
gate=waiting
restored=0
hinted=0
account_made=0
kept_job=0
cleanup() {
  status=$?
  trap '' HUP INT TERM
  trap - EXIT
  # After the permit the pod of z2 writes and then sets the sample back itself: a Job still running is kept, not cut in its writes.
  if [ "$part" = z2 ] && [ "$gate" = permitted ] && [ "$restored" = 0 ]; then
    if [ "$(kc get job "$run-z2" -o 'jsonpath={.status.active}' 2> /dev/null < /dev/null || true)" = 1 ]; then
      objects="$(printf '%s' "$objects" | sed "s| job/$run-z2 configmap/$run-z2||")"
      kept_job=1
      echo "writes: the Job $run-z2 still writes and is kept: its pod sets the sample back itself at the end (at most $timeout s from its start); the result of its restore is not checked here" >&2
    fi
    restore_hint
  fi
  [ "$part" != restore ] || [ "$restored" = 1 ] || restore_hint
  # shellcheck disable=SC2086 # a list of objects
  [ -z "$objects" ] || kc delete $objects --ignore-not-found --wait=false > /dev/null 2>&1 < /dev/null || true
  if uses_token; then delete_secret; fi
  # The client of the service account goes with the run, unless a kept Job still writes or restores with it.
  if [ "$account_made" = 1 ]; then
    account_pods_delete
    if [ "$kept_job" = 1 ]; then
      echo "writes: the temporary client $account_client stays for the kept Job $run-z2; once it ended: make -C infra/k8s writes-account-delete KUBE_DIR=<directory>" >&2
    else
      account_delete || status=1
    fi
  fi
  rm -rf "$staging"
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' HUP INT TERM

params="$out/run-parameters.txt"
{
  echo "started=$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  echo "run=$run part=$part namespace=$namespace"
  echo "revision=$(git -C "$repo" rev-parse HEAD 2> /dev/null || echo unknown)"
  echo "dirty_tools=$(git -C "$repo" status --porcelain -- load infra/k8s/scripts apps/api/src/DemoData 2> /dev/null | wc -l | tr -d ' ') (files of load/, infra/k8s/scripts or the check changed against the revision)"
  for f in load/writes.js load/writes-snapshot.js load/writes-restore.js load/steady.js load/index-check.js load/lib/restore.js \
    load/lib/flows.js infra/k8s/scripts/writes.sh infra/k8s/scripts/writes-lib.sh infra/k8s/scripts/writes_check.py; do
    echo "sha1 $f=$(git -C "$repo" hash-object "$repo/$f" 2> /dev/null || echo unknown)"
  done
  echo "settings=$settings"
  [ -z "${reads_rate:-}" ] || echo "reads=rate $reads_rate before $reads_before after $reads_after mix $reads_mix"
  echo "poll=$poll timeout=$timeout permit_wait=$permit_wait"
  [ "$part" != z1 ] || echo "steady_seconds=$steady_seconds expiry_wait=$expiry_wait verify_timeout=$verify_timeout check_timeout=$check_timeout"
  [ "$part" != restore ] || echo "initial=$WRITES_INITIAL variants=${initial_summary%% *} sha256=${initial_summary#* }"
} > "$params"

# queue_check <name>: a Job of the CronJob queue-check (app:messaging:check), its log in <name>.log; 0 the queues are healthy.
queue_check() {
  qc_job="$run-$1"
  objects="$objects job/$qc_job"
  cronjob_job queue-check "$qc_job" < /dev/null || return 1
  qc_status=0
  wait_job "$qc_job" < /dev/null || qc_status=1
  kc logs "job/$qc_job" > "$out/$1.log" 2>&1 < /dev/null || true
  return "$qc_status"
}

# verify <name> [<wait>]: demo-data:verify in a Job of the template of demo-data, its log in <name>.log; its state (verify_state) in
# verified.
verify() {
  vf_job="$run-$1"
  objects="$objects job/$vf_job"
  vf_deadline=$((verify_timeout + ${2:-0}))
  # A failed call is no result (verified=error), never the end of the target: after Z1 the other checks still run.
  if ! kc create job "$vf_job" --from=cronjob/demo-data --dry-run=client -o json < /dev/null |
    py scripts/writes_check.py verify-job --name "$vf_job" --deadline "$vf_deadline" ${2:+--wait "$2"} > "$out/$1-job.json" ||
    ! kc create -f - > /dev/null < "$out/$1-job.json"; then
    echo "writes: $1: the Job of demo-data:verify could not be created" > "$out/$1.log"
    verified=error
    return 0
  fi
  echo "writes: $1: demo-data:verify started at $(date -u +%H:%M:%S) UTC (at most $vf_deadline s)" >&2
  wait_job "$vf_job" < /dev/null || true
  kc logs "job/$vf_job" > "$out/$1.log" 2>&1 < /dev/null || true
  verified="$(verify_state "$out/$1.log")"
}

# k6_job <name> <script of the pod> <load files> <flags of writes_check.py k6-job> [<extra file>...]: a ConfigMap with the script, the
# functions of measure-lib.sh and load.tgz (the load files of this revision and the extra files at the top), and a Job of the
# template of the CronJob load that runs it; the manifest of the Job is kept as <name>-job.json (no token: only its reference).
k6_job() {
  kj_name="$1" kj_script="$2" kj_files="$3" kj_flags="$4"
  shift 4
  kj_job="$run-$kj_name"
  rm -rf "$staging/load" && mkdir -p "$staging/load/lib" && cp "$repo"/load/lib/*.js "$staging/load/lib/" || return 1
  for kj_file in $kj_files; do cp "$repo/load/$kj_file" "$staging/load/" || return 1; done
  for kj_file in "$@"; do cp "$kj_file" "$staging/load/" || return 1; done
  objects="$objects job/$kj_job configmap/$kj_job"
  {
    printf 'apiVersion: v1\nkind: ConfigMap\nmetadata:\n  name: %s\n  labels: {app.kubernetes.io/name: perf-writes}\ndata:\n  run.sh: |\n' "$kj_job"
    sed 's/^/    /' "$kj_script"
    printf '  lib.sh: |\n'
    sed 's/^/    /' "$here/measure-lib.sh"
    printf 'binaryData:\n  load.tgz: %s\n' "$(tar czf - -C "$staging" load | base64 | tr -d '\n')"
  } | kc apply -f - > /dev/null || return 1
  # shellcheck disable=SC2086 # the flags are words
  kc create job "$kj_job" --from=cronjob/load --dry-run=client -o json < /dev/null |
    py scripts/writes_check.py k6-job --name "$kj_job" --config "$kj_job" $kj_flags > "$out/$kj_name-job.json" || return 1
  kc create -f - > /dev/null < "$out/$kj_name-job.json" || return 1
  echo "writes: $kj_name: Job $kj_job started at $(date -u +%H:%M:%S) UTC" >&2
}

# The start of every script of a pod: the load files and the functions; the output goes whole to /w/run.log, which the pod keeps
# until wait_k6 copied it (hold_results of measure-lib.sh).
pod_start() {
  echo 'set -u'
  echo '. /m/lib.sh'
  echo 'mkdir -p /tmp/l && cd /tmp/l && tar xzf /m/load.tgz && cd load'
  echo 'export API_URL=http://api KEYCLOAK_URL=http://keycloak:8080'
  for kv in $settings; do echo "export $kv"; done
}
pod_end() {
  echo "stages 2>&1 | tee /w/run.log"
  echo "hold_results /w 600"
}

# sample: in z2, kubectl top of the pods and the nodes (top.log, every 15 s) and messenger:stats in worker-commands (queues.log,
# every 30 s), each with its time; a failed reading is only a gap.
sampled_top=0
sampled_queues=0
sample() {
  sp_now="$(date +%s)"
  if [ $((sp_now - sampled_top)) -ge 15 ]; then
    sampled_top="$sp_now"
    { echo "## $(date -u +%Y-%m-%dT%H:%M:%SZ)"; kc top pod 2>&1; kc top node 2>&1; } < /dev/null >> "$out/top.log" || true
  fi
  if [ $((sp_now - sampled_queues)) -ge 30 ]; then
    sampled_queues="$sp_now"
    { echo "## $(date -u +%Y-%m-%dT%H:%M:%SZ)"
      kc exec deploy/worker-commands -- timeout 20 php -d memory_limit=128M bin/console messenger:stats 2>&1; } < /dev/null >> "$out/queues.log" || true
  fi
}

# during <job>: what the target does while a Job of the token runs: deletes the Secret once the pod runs (the variable is in the
# container from its start), and in z2 samples the resources and queues and copies and checks the initial values before the pod
# may write.
secret_gone=0
during() {
  if uses_token && [ "$secret_gone" = 0 ]; then
    dr_phase="$(kc get pods -l "job-name=$1" -o jsonpath='{.items[0].status.phase}' 2> /dev/null < /dev/null || true)"
    case "$dr_phase" in
      Running | Succeeded | Failed) delete_secret; secret_gone=1; echo "writes: the pod runs; the Secret $secret is deleted" >&2 ;;
    esac
  fi
  [ "$part" = z2 ] || return 0
  sample
  [ "$gate" = waiting ] || return 0
  kc exec "job/$1" -- test -e /w/snapshot-ready > /dev/null 2>&1 < /dev/null || return 0
  gate=refused
  if kc exec "job/$1" -- cat /w/initial.json > "$out/initial.json" 2> /dev/null < /dev/null \
    && dr_summary="$(py scripts/writes_check.py snapshot < "$out/initial.json")" \
    && dr_pod="$(kc exec "job/$1" -- sha256sum /w/initial.json 2> /dev/null < /dev/null)" \
    && [ "${dr_pod%% *}" = "${dr_summary#* }" ] \
    && kc exec "job/$1" -- touch /w/permit > /dev/null 2>&1 < /dev/null; then
    gate=permitted
    echo "writes: the initial values of ${dr_summary%% *} variants are in $out/initial.json (sha256 ${dr_summary#* }); the writes may start" >&2
  else
    kc exec "job/$1" -- touch /w/refused > /dev/null 2>&1 < /dev/null || true
    fail_with "the initial values could not be copied or checked: no write was allowed"
  fi
}

# wait_k6 <name> <seconds> <files of the pod>: waits for the k6 Job (calling during), copies /w/run.log to <name>.log and the files
# from the pod once it is ready (hold_results), and falls back to kubectl logs. 1 when the Job did not succeed or its log is not
# whole (log_problem: ##DONE without ##FAILED).
wait_k6() {
  wk_job="$run-$1" wk_waited=0 wk_outcome="" wk_copied=0
  while :; do
    wk_state="$(kc get job "$wk_job" -o jsonpath='{.status.succeeded}/{.status.failed}' 2> /dev/null < /dev/null || echo "?/?")"
    case "$wk_state" in
      1/*) wk_outcome=succeeded; break ;;
      */1 | */2) wk_outcome=failed; break ;;
    esac
    [ "$wk_waited" -lt "$2" ] || { wk_outcome=timeout; break; }
    during "$wk_job"
    if [ "$wk_copied" = 0 ] && kc exec "job/$wk_job" -- test -e /w/ready > /dev/null 2>&1 < /dev/null \
      && kc exec "job/$wk_job" -- cat /w/run.log > "$out/$1.log" 2> /dev/null < /dev/null; then
      wk_copied=1
      for wk_file in $3; do
        kc exec "job/$wk_job" -- cat "$wk_file" > "$out/${wk_file##*/}" 2> /dev/null < /dev/null || rm -f "$out/${wk_file##*/}"
      done
      kc exec "job/$wk_job" -- touch /w/fetched > /dev/null 2>&1 < /dev/null || true
      continue
    fi
    sleep "$poll"
    wk_waited=$((wk_waited + poll))
  done
  if [ "$wk_copied" = 0 ]; then
    echo "writes: the log of $wk_job could not be copied from its pod; kubectl logs keeps only its end" >&2
    kc logs "job/$wk_job" --container=load > "$out/$1.log" 2>&1 < /dev/null || true
  fi
  [ "$wk_outcome" = succeeded ] || { fail_with "the Job $wk_job ended as '$wk_outcome' (log: $out/$1.log)"; return 1; }
  wk_problem="$(log_problem "$out/$1.log")" || { fail_with "the Job $wk_job is incomplete: $wk_problem (log: $out/$1.log)"; return 1; }
  # Only the end of the log: what the run printed earlier (the ordered products of steady.js) is lost, so it is no result.
  [ "$wk_copied" = 1 ] || { fail_with "the log of the Job $wk_job is not whole: kubectl logs keeps only its end (log: $out/$1.log)"; return 1; }
}

# verdict_of <file> <what>: the verdict of a result file of k6; a failure when it did not pass or is missing.
verdict_of() {
  if [ ! -s "$out/$1" ]; then
    fail_with "$2: no result $out/$1"
    return 1
  fi
  vo_verdict="$(py scripts/writes_check.py verdict < "$out/$1")" || { fail_with "$2: $vo_verdict"; return 1; }
  echo "writes: $2: $vo_verdict" >&2
}

# restore_hint [<why>]: how to set the sample back once more. The restore is only "not confirmed": a run refused before its first
# write (R5) has no result of its restore either, and setting the initial values again changes nothing then.
restore_hint() {
  [ "$hinted" = 0 ] || return 0
  [ -s "$out/initial.json" ] || [ "$part" = restore ] || return 0
  hinted=1
  echo "writes: ${1:-the restore is not confirmed (the sample may still have changed values)}; $(if [ "$auth" = token ]; then echo 'the owner runs make -C infra/k8s writes-token, then make -C infra/k8s writes-restore'; else echo 'make -C infra/k8s writes-restore WRITES_AUTH=account'; fi) WRITES_INITIAL=${WRITES_INITIAL:-$out/initial.json} WRITES_OUT=<a new directory> (after consent)" >&2
}

# unanswered_hint: a write without an answer may still be saved by the API after the restore checked the sample, so a passed
# restore is confirmed once more later; an unknown count is treated the same.
unanswered_hint() {
  uh_count="$(py scripts/writes_check.py unanswered < "$out/writes.json" 2> /dev/null)" || uh_count="an unknown number of"
  [ "$uh_count" = 0 ] || restore_hint "$uh_count writes had no answer and the API may still save one after the restore: run the restore again later to confirm it"
}

queue_check queue-before || refuse "the queues are not healthy before the run (log: $out/queue-before.log)"
if uses_token && [ "$auth" = account ]; then
  # The temporary service account (writes-account.sh), made only now that the run is confirmed and the queues are healthy.
  account_made=1
  account_create || { account_made=0; refuse "the temporary client $account_client could not be created"; }
elif uses_token; then
  # The time since the Secret was made grows by the confirmation and the check of the queues: once more just before the pod.
  problem="$(token_problem)"
  [ -z "$problem" ] || refuse "$problem" "a new token: make -C infra/k8s writes-token"
fi

case "$part" in
  z2)
    script="$out/z2-pod.sh"
    # shellcheck disable=SC1003,SC2016 # the lines are the script of the pod: expanded there, not here
    {
      pod_start
      echo 'stages() {'
      echo "echo '##BEGIN snapshot'"
      echo 'SNAPSHOT_FILE=/w/initial.json REFRESH_FILE=/w/refresh k6 run --quiet writes-snapshot.js > /tmp/k6.out 2>&1'
      echo 'rc=$?; cat /tmp/k6.out; echo "##SNAPSHOT exit=$rc"'
      echo 'if [ "$rc" != 0 ] || [ ! -s /w/initial.json ]; then echo "##FAILED snapshot exit=$rc"; echo "##DONE"; return; fi'
      [ "$auth" = account ] ||
        echo '[ -s /w/refresh ] || { echo "##FAILED snapshot: no renewed refresh token, nothing written"; echo "##DONE"; return; }'
      echo ': > /w/snapshot-ready'
      echo 'waited=0'
      echo "while [ ! -e /w/permit ] && [ ! -e /w/refused ] && [ \"\$waited\" -lt $permit_wait ]; do sleep 1; waited=\$((waited + 1)); done"
      echo 'if [ ! -e /w/permit ] || [ -e /w/refused ]; then echo "##FAILED permit: the initial values were not copied, nothing written"; echo "##DONE"; return; fi'
      if [ -n "${reads_rate:-}" ]; then
        # In the background, so $! is k6 itself: SIGTERM ends it gracefully (its CSV and summary are written, exit 105).
        echo "echo '##BEGIN reads'"
        # STEADY_SECONDS is only an upper bound (SIGTERM ends the reads), so the summary of steady.js (requests per STEADY_SECONDS)
        # is no result and stays in the pod; the result is reads-windows.json. STEADY_MAX_VUS bounds the memory of the pod, which
        # holds writes.js too: an iteration that finds no free VU is a dropped iteration, counted in its window.
        echo "MIX=$reads_mix STEADY_RATE=$reads_rate CHECKOUT_VUS=0 STEADY_SECONDS=$timeout STEADY_MAX_VUS=150 STEADY_RESULT=/tmp/reads.json \\"
        echo '  k6 run --quiet --out csv=/w/reads.csv.gz steady.js > /tmp/reads.out 2>&1 &'
        echo 'reads=$!'
        echo "sleep $reads_before"
      fi
      # The service account has no refresh token: writes.js gets the client secret of the Secret, as the snapshot did.
      [ "$auth" = account ] || echo 'ADMIN_REFRESH_TOKEN="$(cat /w/refresh)"; export ADMIN_REFRESH_TOKEN; rm -f /w/refresh'
      echo "echo '##BEGIN writes'"
      echo 'WRITE_SNAPSHOT=/w/initial.json WRITE_RESTORE=1 WRITE_LOGOUT=1 WRITES_RESULT=/w/writes.json RESTORE_RESULT=/w/restore.json \'
      echo '  k6 run --quiet writes.js > /tmp/k6.out 2>&1'
      echo 'rc=$?; cat /tmp/k6.out; echo "##WRITES exit=$rc"'
      if [ -n "${reads_rate:-}" ]; then
        echo "sleep $reads_after"
        echo 'kill -TERM "$reads" 2> /dev/null; wait "$reads"; rrc=$?; cat /tmp/reads.out; echo "##READS exit=$rrc"'
      fi
      echo "echo '##DONE'"
      echo '}'
      pod_end
    } > "$script"
    if k6_job z2 "$script" "writes.js writes-snapshot.js${reads_rate:+ steady.js}" "--deadline $timeout --token $token_mode"; then
      wait_k6 z2 "$timeout" "/w/writes.json /w/restore.json${reads_rate:+ /w/reads.csv.gz}" || true
    else
      fail_with "the Job z2 could not be created: nothing was written"
    fi
    [ "$gate" = permitted ] || [ -n "$failures" ] || fail_with "the pod never wrote its initial values: nothing was written"
    if [ "$gate" = permitted ]; then
      verdict_of writes.json "writes (exit $(marker_exit "$out/z2.log" WRITES))" || true
      if verdict_of restore.json "restore"; then restored=1; unanswered_hint; else restore_hint; fi
      # The reads are a measurement beside the writes: without them the run is no result, but the restore is not in question.
      if [ -n "${reads_rate:-}" ]; then
        # window prints "<started> <ended> <restored>", restored "-" when the restore did not end (no quiet window after it).
        rw_restored=
        if [ -s "$out/reads.csv.gz" ] && rw="$(py scripts/writes_check.py window < "$out/writes.json")" &&
          rw_rest="${rw#* }" && { [ "${rw_rest#* }" = - ] || rw_restored="${rw_rest#* }"; } &&
          py scripts/writes_check.py reads --started "${rw%% *}" --ended "${rw_rest%% *}" ${rw_restored:+--restored "$rw_restored"} < "$out/reads.csv.gz" > "$out/reads-windows.json"; then
          echo "writes: the reads beside the writes are split into windows in $out/reads-windows.json" >&2
        else
          fail_with "the reads beside the writes have no result (reads.csv.gz or the window of the writes in writes.json is missing)"
        fi
      fi
    fi
    ;;
  restore)
    script="$out/restore-pod.sh"
    # shellcheck disable=SC1003,SC2016 # the lines are the script of the pod: expanded there, not here
    {
      pod_start
      echo 'stages() {'
      echo "echo '##BEGIN restore'"
      echo 'WRITE_SNAPSHOT=/tmp/l/load/initial.json WRITE_LOGOUT=1 RESTORE_RESULT=/w/restore.json k6 run --quiet writes-restore.js > /tmp/k6.out 2>&1'
      echo 'rc=$?; cat /tmp/k6.out; echo "##RESTORE exit=$rc"'
      echo "echo '##DONE'"
      echo '}'
      pod_end
    } > "$script"
    cp "$WRITES_INITIAL" "$staging/initial.json"
    if k6_job restore "$script" "writes-restore.js" "--deadline $timeout --token $token_mode" "$staging/initial.json"; then
      wait_k6 restore "$timeout" "/w/restore.json" || true
    else
      fail_with "the Job restore could not be created"
    fi
    if verdict_of restore.json "restore"; then restored=1; else restore_hint; fi
    ;;
  z1)
    verify verify-before
    [ "$verified" != error ] || refuse "demo-data:verify gave no result before the run (log: $out/verify-before.log)"
    script="$out/z1-pod.sh"
    # shellcheck disable=SC1003,SC2016 # the lines are the script of the pod: expanded there, not here
    {
      pod_start
      echo 'stages() {'
      echo "echo '##BEGIN steady'"
      echo 'LOG_ORDERED=1 k6 run --quiet steady.js > /tmp/k6.out 2>&1'
      echo 'rc=$?; cat /tmp/k6.out; k6_outcome steady $rc /out/steady.json'
      echo "echo '##DONE'"
      echo '}'
      pod_end
    } > "$script"
    # From here on orders exist: every check after runs whatever the run of k6 did.
    if k6_job steady "$script" "steady.js" "--deadline $((steady_seconds + 1800)) --out"; then
      wait_k6 steady "$((steady_seconds + 1800))" "/out/steady.json" || true
    else
      fail_with "the Job steady could not be created (the checks after the run still run)"
    fi
    touch "$out/steady.log"
    ordered_products "$out/steady.log" > "$out/ordered.txt" || true
    echo "writes: $(wc -l < "$out/ordered.txt" | tr -d ' ') ordered products" >&2
    verify verify-after "$expiry_wait"
    if [ "$verified" = error ]; then
      fail_with "demo-data:verify gave no result after the run (log: $out/verify-after.log)"
    else
      new_violations "$out/verify-before.log" "$out/verify-after.log" > "$out/violations-new.txt"
      [ ! -s "$out/violations-new.txt" ] || fail_with "$(wc -l < "$out/violations-new.txt" | tr -d ' ') new violations of demo-data:verify ($out/violations-new.txt)"
    fi
    queue_check queue-after || fail_with "the queues are not healthy after the run (log: $out/queue-after.log)"
    if [ -s "$out/ordered.txt" ]; then
      script="$out/index-pod.sh"
      # shellcheck disable=SC1003,SC2016 # the lines are the script of the pod: expanded there, not here
      {
        pod_start
        echo 'stages() {'
        echo "echo '##BEGIN index-check'"
        echo "ORDERED_FILE=/tmp/l/load/ordered.txt INDEX_CHECK_RESULT=/w/index-check.json CHECK_TIMEOUT_SECONDS=$check_timeout k6 run --quiet index-check.js > /tmp/k6.out 2>&1"
        echo 'rc=$?; cat /tmp/k6.out; echo "##INDEX exit=$rc"'
        echo "echo '##DONE'"
        echo '}'
        pod_end
      } > "$script"
      if k6_job index-check "$script" "index-check.js" "--deadline $((check_timeout + 1800))" "$out/ordered.txt"; then
        wait_k6 index-check "$((check_timeout + 1800))" "/w/index-check.json" || true
        verdict_of index-check.json "index check" || true
      else
        fail_with "the Job index-check could not be created"
      fi
    else
      fail_with "no ordered product in the log of steady.js: the index check could not run"
    fi
    grep -qx '##K6 steady exit=0' "$out/steady.log" 2> /dev/null ||
      fail_with "steady.js is no measurement at the rate (see $out/steady.log and steady.json)"
    ;;
esac

if uses_token; then queue_check queue-after || fail_with "the queues are not healthy after the run (log: $out/queue-after.log)"; fi

echo "finished=$(date -u +%Y-%m-%dT%H:%M:%SZ)" >> "$params"
if [ -n "$failures" ]; then
  echo "writes: NOT PASSED:$failures" >&2
  echo "writes: results in $out" >&2
  exit 1
fi
echo "writes: done, every check passed; results in $out"
