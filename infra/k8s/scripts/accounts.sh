#!/bin/sh
# Reconciles the generated accounts in Keycloak with the profile of the CronJob demo-data (demo-data:accounts), a Job of its own:
# make -C infra/k8s accounts PROFILE=<profile> KUBE_DIR=<directory>. make generate leaves Keycloak untouched, so this is the only way the
# accounts get there; run it when the account set changes (another profile, seed or version of the generator, a new or restored Keycloak).
# It changes only the accounts of the group demo-data-generated of the realms shop and backoffice (no data of the shop), so it asks only
# the question of consent: the word tak. It runs only after the consent of the user in the conversation that names the operation, the host
# and the profile. The run: docs/features/demo-data/spec.md, "Konta w Keycloak".
#
# Environment:
#   PROFILE                 the profile of the CronJob demo-data (demoData.profile of the deployed values)
#   KUBE_DIR (required), KUBE_NETWORK (host), KUBE_NAMESPACE (shop)
#   GENERATE_POLL (30)      seconds between two readings of the Job
#
# Checks, without changes: the CronJob demo-data is there and suspended, PROFILE is its profile, no Job demo-data-run is active (a finished
# one is deleted and replaced: the name protects against two generators, and against an accounts run beside a generator) and no other Job
# runs. Then it asks for tak, reads the active Jobs again, runs the Job demo-data-run with DEMO_DATA_CONFIRM=accounts (scripts/demo-data.sh
# of the chart: the same floor of the free space of the node as a profile, the time limit of the profile) and waits for it.
#
# Exit codes: 0 the Job completed; 1 refused, not confirmed or failed (the message says which step); 2 wrong arguments or environment.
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

usage() {
  printf 'accounts: %s\n' "$1" >&2
  echo "accounts: usage: make -C infra/k8s accounts PROFILE=<the profile of the CronJob demo-data> KUBE_DIR=<directory>" >&2
  echo "accounts: nothing was changed" >&2
  exit 2
}
refuse() {
  printf 'accounts: %s\n' "$*" >&2
  echo "accounts: nothing was changed" >&2
  exit 1
}

profile="${PROFILE:-}"
printf '%s\n' "$profile" | grep -Eqx '[a-z][a-z0-9-]{0,30}' || usage "PROFILE '$profile' is not the name of a profile"
[ "$profile" != seed ] || usage "PROFILE=seed has no accounts: name the profile of the CronJob demo-data"
read_environment
# The answer is read from the standard input of the script; every other command reads nothing (docker run -i would take it).
exec 3<&0 < /dev/null
job=demo-data-run

# 1. Checks, without changes.
cron_json="$(kc get cronjob demo-data --ignore-not-found -o json)" || refuse "cannot read the CronJob demo-data"
[ -n "$cron_json" ] || refuse "there is no CronJob demo-data in the namespace $namespace (demoData.enabled of the deployed values)"
cron_fields="$(printf '%s' "$cron_json" | py -c '
import json, sys
spec = json.load(sys.stdin)["spec"]
container = spec["jobTemplate"]["spec"]["template"]["spec"]["containers"][0]
argument = lambda name: next((a.split("=", 1)[1] for a in container.get("command") or [] if a.startswith(name + "=")), "-")
print(str(spec.get("suspend") is True).lower(), argument("--profile"))')" || refuse "cannot read the CronJob demo-data"
# shellcheck disable=SC2086 # two words
set -- $cron_fields
cron_suspend="$1" cron_profile="$2"
[ "$cron_suspend" = true ] || refuse "the CronJob demo-data is not suspended (the chart has it suspended)"
[ "$profile" = "$cron_profile" ] ||
  refuse "PROFILE=$profile is not the profile $cron_profile of the CronJob demo-data (another one needs demoData.profile and a deployment)"

previous="$(kc get job "$job" --ignore-not-found -o json)" || refuse "cannot read the Job $job"
if [ -n "$previous" ]; then
  previous_state="$(printf '%s' "$previous" | job_state)"
  case "${previous_state%% *}" in
    Complete | Failed) ;;
    *) refuse "the Job $job is active (${previous_state%% *}): a generator or an accounts run is going on, or one that was stopped; wait for it (make status)" ;;
  esac
fi
active="$(active_jobs)" || refuse "cannot read the Jobs of the namespace $namespace"
[ -z "$active" ] || refuse "Jobs are active in the namespace $namespace: $active (wait for them to finish)"

# 2. What it will do, and the confirmation.
server="$(kubectl config view --minify -o 'jsonpath={.clusters[0].cluster.server}' 2>/dev/null)" || server="(unknown)"
cat <<EOT
accounts: the cluster $server ($KUBE_DIR/config), namespace $namespace
  - RECONCILED now: the generated accounts in Keycloak (realms shop and backoffice) with PROFILE=$profile (a Job $job of the CronJob demo-data); accounts of the group demo-data-generated that are not in the profile are deleted, missing ones created; no other account is changed
  - the data of the shop, the shop itself and the rule shop-closed are not touched
EOT
printf 'accounts: type tak to go on: '
answer=""
IFS= read -r answer <&3 || answer=""
echo
[ "$answer" = tak ] || refuse "not confirmed (no 'tak')"

# 3. The run. Right before the Job, once more: a Job started since the checks stops the run before anything changes.
active="$(active_jobs)" || refuse "cannot read the Jobs of the namespace $namespace"
[ -z "$active" ] || refuse "Jobs are active in the namespace $namespace now: $active; nothing was started"
kc delete job "$job" --cascade=foreground --wait=true --ignore-not-found > /dev/null || refuse "the Job $job of the run before could not be deleted"
cronjob_job demo-data "$job" "DEMO_DATA_CONFIRM=accounts" || refuse "the Job $job could not be created from the CronJob demo-data"
echo "accounts: the Job $job runs (its log and the metrics go to Grafana Cloud); this target only waits"
if ! RESTORE_POLL_SECONDS="$poll" wait_job "$job"; then
  reason="$(kc get pods -l "batch.kubernetes.io/job-name=$job" -o 'jsonpath={.items[*].status.containerStatuses[*].state.terminated.message}' 2>/dev/null)" || reason=""
  printf 'accounts: FAILED: the Job %s did not complete: %s\n' "$job" "${reason:-no reason in the termination log of its pod (the log is in Grafana Cloud)}" >&2
  echo "accounts: the accounts may be reconciled in part; run it again (it does the same whatever the previous run did)" >&2
  exit 1
fi
echo "accounts: the Job $job completed"
