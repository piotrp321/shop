#!/bin/sh
# shellcheck disable=SC2154 # namespace is set by the script that sources this file
# Sourced by load.sh, generate.sh, accounts.sh and reindex.sh after tools.sh: the Jobs of a cluster through kubectl
# (KUBECONFIG, KUBE_NETWORK) in the namespace $namespace.
#
#   cronjob_job <cronjob> <job> [VAR=value...]
#                                          creates the Job <job> from the template of a CronJob (kubectl create job --from,
#                                          the variables set in every container by kubectl set env --local); no other object
#   job_logs <job> <container>...          the logs of the containers of its pod that ran, in this order, each line prefixed
#                                          with [<container>] (kubectl logs --all-containers fails on a container that never
#                                          started, which a failed stage of a sequence of init containers leaves)
#   wait_job <job>                         waits until the Job completes (status 0) or fails (status 1), at most its
#                                          activeDeadlineSeconds (after it Kubernetes fails the Job anyway)
#
# JOB_POLL_SECONDS (5) is the time between two readings of a Job.

cronjob_job() {
  cronjob_source="$1" cronjob_name="$2"
  shift 2
  cronjob_manifest="$(kubectl -n "$namespace" create job "$cronjob_name" "--from=cronjob/$cronjob_source" --dry-run=client -o json)" || return 1
  if [ "$#" -gt 0 ]; then
    # kubectl set env prints nothing for an object the variables do not change (the template has them already).
    cronjob_changed="$(printf '%s' "$cronjob_manifest" | kubectl set env --local -f - -o json "$@")" || return 1
    [ -z "$cronjob_changed" ] || cronjob_manifest="$cronjob_changed"
  fi
  printf '%s' "$cronjob_manifest" | kubectl -n "$namespace" create -f - > /dev/null
}

job_logs() {
  job_logs_job="$1"
  shift
  for job_logs_container in "$@"; do
    if job_logs_output="$(kubectl -n "$namespace" logs "job/$job_logs_job" "--container=$job_logs_container" 2>/dev/null)"; then
      [ -z "$job_logs_output" ] || printf '%s\n' "$job_logs_output" | tail -n 40 | sed "s/^/[$job_logs_container] /"
    fi
  done
}

# job_state: a Job (JSON) on the standard input; prints its state (Complete, Failed or Running) and its activeDeadlineSeconds.
job_state() {
  py -c '
import json, sys
try:
    job = json.load(sys.stdin)
except ValueError:
    print("Unknown 0")
    sys.exit(0)
true = {c.get("type") for c in job.get("status", {}).get("conditions") or [] if c.get("status") == "True"}
state = "Failed" if "Failed" in true else "Complete" if "Complete" in true else "Running"
print(state, job.get("spec", {}).get("activeDeadlineSeconds") or 0)
'
}

wait_job() {
  wait_deadline=""
  while :; do
    wait_now="$(date +%s)"
    # shellcheck disable=SC2046 # the state and the deadline, two words
    set -- "$1" $(kubectl -n "$namespace" get job "$1" -o json | job_state)
    if [ -z "$wait_deadline" ]; then
      # A Job without a deadline (or not readable yet) is given three hours.
      wait_limit="${3:-0}"
      [ "$wait_limit" -gt 0 ] || wait_limit=10800
      wait_deadline=$((wait_now + wait_limit))
    fi
    case "${2:-}" in
      Complete) return 0 ;;
      Failed) echo "the Job $1 failed" >&2; return 1 ;;
    esac
    if [ "$wait_now" -ge "$wait_deadline" ]; then
      echo "the Job $1 did not finish in its activeDeadlineSeconds ($wait_limit s)" >&2
      return 1
    fi
    sleep "${JOB_POLL_SECONDS:-5}"
  done
}
