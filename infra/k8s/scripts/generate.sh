#!/bin/sh
# Replaces the data of the shop with the demo data of a profile, or with the seed again:
# make -C infra/k8s generate PROFILE=<seed|profile>. It REPLACES the data, so it runs only after the consent of the
# user in the conversation that names the operation, the host and the profile. It neither closes nor opens the shop and
# does not touch the policy public-entry: the shop stays as it was (make close and make open change it). The run and the checks:
# docs/features/demo-scale/spec.md, "Cel make -C infra/k8s generate".
#
# Environment:
#   PROFILE                 seed, or any profile of apps/api/fixtures/demo-data/profiles.yaml (nothing in the chart or the deployment names it)
#   KUBECONFIG (default ~/.kube/config), KUBE_NETWORK (host), KUBE_NAMESPACE (shop)
#   DEMO_PHOTOS_ENV_FILE    the read access of the photo pool (~/.config/shop/demo-photos.env), when the CronJob reads its Secret
#   GENERATE_PROFILES_FILE  diskPeakGb of the profiles (apps/api/fixtures/demo-data/profiles.yaml)
#   GENERATE_POLL (30)      seconds between two readings of the Job
#
# Checks, without changes: the CronJob demo-data is there and suspended, PROFILE is the seed or a profile of the profiles file, no Job
# demo-data-run is active (a finished one is deleted and replaced) and no other Job runs (active_jobs of scripts/shop-closed.sh: a
# reindex or a migration must not run under the generator; the Jobs of the short checks do not count), the file of the photo pool when
# the profile reads it, and the disk: the free space of every node plus the space the reset frees (the tables it truncates and the
# search index behind the alias products that it replaces: read_reset_freed of scripts/demo-data-lib.sh) must be at least 1.1 x
# diskPeakGb of the profile (the seed has no such requirement). Then it says what will be deleted, reads the active Jobs again
# (one started since the checks stops the run before anything changes), and only then the Secret of the photo pool, the
# Job, the wait and the log. The Secret is deleted on every exit (HUP, INT and TERM too); a KILL leaves it, and the next run replaces it.
# The Job gets the profile from here (DEMO_DATA_CONFIRM=generate, DEMO_DATA_PROFILE; charts/shop/files/scripts/demo-data.sh); nothing
# watches the free space during the run. A Job that refuses before it starts (exit 64 or 74) leaves the data as it was, and this
# target says so.
#
# Exit codes: 0 the Job completed; 1 refused or failed (the message says which step); 2 wrong arguments or environment.
set -eu
set -f

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"
# shellcheck source=kube-jobs.sh
. "$here/kube-jobs.sh"
# shellcheck source=demo-data-lib.sh
. "$here/demo-data-lib.sh"
# shellcheck source=shop-closed.sh
. "$here/shop-closed.sh"
DEMO_DATA_TOOL=generate

usage() {
  printf 'generate: %s\n' "$1" >&2
  echo "generate: usage: make -C infra/k8s generate PROFILE=<seed or a profile of apps/api/fixtures/demo-data/profiles.yaml>" >&2
  echo "generate: nothing was changed" >&2
  exit 2
}
refuse() {
  printf 'generate: %s\n' "$*" >&2
  echo "generate: nothing was changed" >&2
  exit 1
}
# fail <reason>: after the checks. The shop is never closed or opened by this target, so only the data depends on the stage.
stage=checked
fail() {
  printf 'generate: FAILED: %s\n' "$1" >&2
  echo "generate: the policy public-entry was not touched: the shop is as it was (make status)" >&2
  case "$stage" in
    checked) echo "generate: the data is as it was" >&2 ;;
    *) echo "generate: the data may be replaced in part (the log of the Job $job is in Grafana Cloud); a step that has its own target, such as make reindex, runs alone" >&2 ;;
  esac
  exit 1
}

profile="${PROFILE:-}"
printf '%s\n' "$profile" | grep -Eqx '[a-z][a-z0-9_-]{0,30}' || usage "PROFILE '$profile' is neither seed nor the name of a profile"
read_environment
profiles_file="${GENERATE_PROFILES_FILE:-$TOOLS_REPO/apps/api/fixtures/demo-data/profiles.yaml}"
DEMO_PHOTOS_ENV_FILE="${DEMO_PHOTOS_ENV_FILE:-$HOME/.config/shop/demo-photos.env}"
# The profile is checked against the profiles file before the cluster is touched.
if [ "$profile" != seed ]; then
  read_disk_peak "$profile" "$profiles_file" || usage "$demo_data_error"
fi
# No command reads the standard input of the script (docker run -i would take it).
exec < /dev/null
job=demo-data-run
secret_made=0 job_made=0 scaled=0
cleanup() {
  status=$?
  # A second signal does not cut the cleaning short.
  trap '' HUP INT TERM
  trap - EXIT
  if [ "$secret_made" = 1 ] && ! kc delete secret "$cron_secret" --ignore-not-found > /dev/null 2>&1; then
    echo "generate: the Secret $cron_secret of the photo pool could not be deleted: delete it (make status shows it); the next make generate replaces it" >&2
  fi
  # Back to the replicas of the chart when the Job ended (completed or failed); after a signal the Job may run on and needs them.
  if [ "$scaled" = 1 ]; then
    if [ "$status" -ge 128 ]; then
      echo "generate: worker-indexing stays at $rebuild_replicas replicas while the Job runs on; afterwards: kubectl -n $namespace scale deployment worker-indexing --replicas=$back_replicas" >&2
    else
      kc scale deployment worker-indexing "--replicas=$back_replicas" > /dev/null 2>&1 ||
        echo "generate: worker-indexing could not be scaled back: kubectl -n $namespace scale deployment worker-indexing --replicas=$back_replicas" >&2
    fi
  fi
  [ "$status" -lt 128 ] || [ "$job_made" = 0 ] ||
    echo "generate: stopped; the Job $job may run on (make status)" >&2
  exit "$status"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM
counts_sql="SELECT (SELECT count(*) FROM catalog_product), (SELECT count(*) FROM ordering_order)"

# 1. Checks, without changes.
cron_json="$(kc get cronjob demo-data --ignore-not-found -o json)" || refuse "cannot read the CronJob demo-data"
[ -n "$cron_json" ] || refuse "there is no CronJob demo-data in the namespace $namespace (demoData.enabled of the deployed values)"
cron_fields="$(printf '%s' "$cron_json" | py -c '
import json, sys
spec = json.load(sys.stdin)["spec"]
container = spec["jobTemplate"]["spec"]["template"]["spec"]["containers"][0]
secret = next((((v.get("valueFrom") or {}).get("secretKeyRef") or {}).get("name", "-") for v in container.get("env") or []
               if v.get("name") == "DEMO_PHOTOS_ENDPOINT"), "-")
print(str(spec.get("suspend") is True).lower(), secret)')" ||
  refuse "cannot read the CronJob demo-data"
# shellcheck disable=SC2086 # two words
set -- $cron_fields
cron_suspend="$1" cron_secret="$2"
[ "$cron_secret" != - ] || cron_secret=""
[ "$cron_suspend" = true ] || refuse "the CronJob demo-data is not suspended (the chart has it suspended)"

# The Job demo-data-run is the only protection against two generators: an active one refuses, a finished one is replaced below.
previous="$(kc get job "$job" --ignore-not-found -o json)" || refuse "cannot read the Job $job"
if [ -n "$previous" ]; then
  previous_state="$(printf '%s' "$previous" | job_state)"
  case "${previous_state%% *}" in
    Complete | Failed) ;;
    *) refuse "the Job $job is active (${previous_state%% *}): another generator runs, or one that was stopped; wait for it (make status)" ;;
  esac
fi
active="$(active_jobs)" || refuse "cannot read the Jobs of the namespace $namespace"
[ -z "$active" ] || refuse "Jobs are active in the namespace $namespace: $active (wait for them to finish)"

photos_needed=0
if [ "$profile" != seed ] && [ -n "$cron_secret" ]; then
  photos_needed=1
  read_photo_access "$DEMO_PHOTOS_ENV_FILE" || {
    printf 'generate: PROFILE=%s takes the photos of the photo pool (the CronJob reads the Secret %s), and %s\n' "$profile" "$cron_secret" "$demo_data_error" >&2
    echo "generate: nothing was changed" >&2
    exit 2
  }
fi

# The disk: the free space of every node (the kubelet, a number) plus what the reset frees must be at least 1.1 x diskPeakGb (GB is
# 10^9 bytes). The seed has no requirement (it needs less than 2 GiB); what the reset frees is only shown.
freed=0 freed_text="unknown"
if read_reset_freed; then
  freed=$((reset_freed_pg + reset_freed_es))
  freed_text="$(awk -v pg="$reset_freed_pg" -v es="$reset_freed_es" 'BEGIN { printf "%.2f GB (tables of Postgres %.2f GB, search index %.2f GB)", (pg + es) / 1000000000, pg / 1000000000, es / 1000000000 }')"
elif [ "$profile" != seed ]; then
  refuse "$demo_data_error (the disk rule needs the space the reset frees)"
fi
need=0 need_text="no requirement (the seed)"
if [ "$profile" != seed ]; then
  need="$(awk -v peak="$disk_peak" 'BEGIN { printf "%.0f", peak * 11 * 100000000 }')"
  need_text="$(awk -v b="$need" 'BEGIN { printf "%.2f", b / 1000000000 }') GB (1.1 x diskPeakGb $disk_peak GB of $profile)"
fi
nodes="$(kubectl get nodes -o 'jsonpath={.items[*].metadata.name}')" || refuse "cannot read the nodes of the cluster"
[ -n "$nodes" ] || refuse "the cluster has no node"
free_text=""
for node in $nodes; do
  free="$(kubectl get --raw "/api/v1/nodes/$node/proxy/stats/summary" | py -c '
import json, sys
value = json.load(sys.stdin).get("node", {}).get("fs", {}).get("availableBytes")
print(value if isinstance(value, int) and not isinstance(value, bool) and value >= 0 else "")')" || free=""
  case "$free" in "" | *[!0-9]*) refuse "cannot read the free space of the node $node (the kubelet, node.fs.availableBytes) as a number" ;; esac
  available=$((free + freed))
  free_gb="$(awk -v b="$free" 'BEGIN { printf "%.2f", b / 1000000000 }')"
  available_gb="$(awk -v b="$available" 'BEGIN { printf "%.2f", b / 1000000000 }')"
  [ "$available" -ge "$need" ] ||
    refuse "the node $node has $free_gb GB free and the reset frees $freed_text: $available_gb GB; PROFILE=$profile needs at least $need_text"
  free_text="$free_text${free_text:+, }$node $free_gb GB free, $available_gb GB with what the reset frees"
done

# 2. What it will do, and the confirmation.
server="$(kubectl config view --minify -o 'jsonpath={.clusters[0].cluster.server}' 2>/dev/null)" || server="(unknown)"
counts="$(kc exec statefulset/postgres -- psql -U shop -d shop -tA -c "$counts_sql" 2>/dev/null | tr -d '\r' | head -n 1)" || counts=""
case "$counts" in *"|"*) ;; *) counts="unknown|unknown" ;; esac
shop_text="$(shop_state 2> /dev/null)" || shop_text="in an unknown state"
cat <<EOT
generate: the cluster $server ($KUBECONFIG), namespace $namespace
  - DELETED now: ${counts%%|*} products and ${counts#*|} orders, with the rest of the data of the catalog, pricing, inventory, ordering and payment modules; REPLACED with PROFILE=$profile (a Job $job of the CronJob demo-data)
  - the reset frees $freed_text
  - the free space: $free_text (needed: $need_text)
  - the shop stays as it is, $shop_text: this target does not close or open it
EOT

# 3. The generation. Right before the Secret, once more: a Job started since the checks (another generator, a reindex) stops the run
# before anything changes, so an active Job demo-data-run is never deleted. This does not exclude two operators who confirm at the same
# moment (the window between this read and the delete): the fixed name of the Job, which the second create refuses, protects there.
active="$(active_jobs)" || fail "cannot read the Jobs of the namespace $namespace"
[ -z "$active" ] || fail "Jobs are active in the namespace $namespace now: $active; nothing is deleted"
if [ "$photos_needed" = 1 ]; then
  secret_made=1
  kc delete secret "$cron_secret" --ignore-not-found > /dev/null || fail "the Secret $cron_secret could not be deleted"
  create_photo_secret "$cron_secret" || fail "$demo_data_error"
fi
# The reindex at the end of the run is written by worker-indexing: the replicas of a rebuild (as make reindex sets them, read from the
# CronJob reindex; none when the chart does not scale them or for the seed, whose index is small) from the start to the end of the Job.
rebuild_replicas="" back_replicas=""
if [ "$profile" != seed ]; then
  scale_args="$(kc get cronjob reindex -o 'jsonpath={.spec.jobTemplate.spec.template.spec.initContainers[?(@.name=="indexing-scale-up")].args[2]} {.spec.jobTemplate.spec.template.spec.initContainers[?(@.name=="indexing-scale-back")].lifecycle.preStop.exec.command[3]}' 2>/dev/null)" || scale_args=""
  rebuild_replicas="${scale_args%% *}" back_replicas="${scale_args#* }"
  rebuild_replicas="${rebuild_replicas#--replicas=}" back_replicas="${back_replicas#--replicas=}"
fi
case "$rebuild_replicas $back_replicas" in
  ' ' | ' '* | *' ' | *[!0-9' ']*) rebuild_replicas="" ;;
  *)
    kc scale deployment worker-indexing "--replicas=$rebuild_replicas" > /dev/null || fail "worker-indexing could not be scaled to $rebuild_replicas replicas"
    scaled=1
    echo "generate: worker-indexing scaled to $rebuild_replicas replicas for the run (back to $back_replicas at its end)"
    ;;
esac
# The Job of the run before goes with its pod.
stage=replacing
kc delete job "$job" --cascade=foreground --wait=true --ignore-not-found > /dev/null || fail "the Job $job of the run before could not be deleted"
job_made=1
if [ "$profile" = seed ]; then
  set -- DEMO_DATA_CONFIRM=seed
else
  set -- DEMO_DATA_CONFIRM=generate "DEMO_DATA_PROFILE=$profile"
fi
cronjob_job demo-data "$job" "$@" || fail "the Job $job could not be created from the CronJob demo-data"
echo "generate: the Job $job runs (its log and the metrics go to Grafana Cloud); this target only waits"
job_ok=1
JOB_POLL_SECONDS="$poll" wait_job "$job" || job_ok=0
if [ "$job_ok" = 0 ]; then
  reason="$(kc get pods -l "batch.kubernetes.io/job-name=$job" -o 'jsonpath={.items[*].status.containerStatuses[*].state.terminated.message}' 2>/dev/null)" || reason=""
  # The wrapper of the Job words a refusal before the start (exit 64: arguments, exit 74: too little room) "... nothing was started".
  case "$reason" in "exit 64: "* | "exit 74: "* | "exit 75: "*"nothing was started"*) stage=checked ;; esac
  fail "the Job $job did not complete: ${reason:-no reason in the termination log of its pod (the log is in Grafana Cloud)}"
fi
echo "generate: the Job $job completed; the shop was not closed or opened (make close, make open)"
