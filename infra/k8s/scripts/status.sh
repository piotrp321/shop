#!/bin/sh
# The state of the environment, read over SSH: `make -C infra/k8s status HOST=<user>@<address>`. Prints the applications of
# Argo CD, the pods and the jobs of the namespace shop, and the logs of every job of the namespace that failed (the Failed
# condition; the reaction to the alerts of a failed CronJob): of all the pods of the job, so of every attempt
# (backoffLimit), while they exist; the containers whose log cannot be read (the ones after a failed init container never
# started) are skipped, the log of the others is printed. Last, the state of the demo data (docs/features/demo-scale/spec.md):
# whether the shop is closed (the podSelector of the NetworkPolicy public-entry), the Job demo-data-run of make generate and its state, the active
# Jobs, whether the Secret of the photo pool is left (the next make generate replaces it) and the
# last line of the log of the newest Job initialize (its row counts; it says so when no pod of the Job is left). Then the test accounts
# of the panel and whether each is enabled (enabled only during a window of measurement), and whether the CronJob demo-traffic is
# suspended (only during a window of measurement). Changes nothing. Exit code 1 when any read failed.
#
# Usage: status.sh <user@address>      Environment: SSH_OPTS
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"
# shellcheck source=remote.sh
. "$here/remote.sh"

check_host status "${1:-}"
failed=0
section() {
  title="$1"
  shift
  printf '\n== %s\n' "$title"
  remote_root k3s kubectl "$@" || { echo "status: could not read $title" >&2; failed=1; }
}
section "applications of Argo CD (sync and health)" -n argocd get applications.argoproj.io
section "pods of the namespace shop" -n shop get pods -o wide
section "jobs of the namespace shop" -n shop get jobs

# The jobs with the Failed condition, then the logs of each (every pod of the job by its label, all containers, the last lines of
# each; --ignore-errors skips a container that has no log, instead of ending kubectl before the log of the init container that
# failed, the cause, is printed): the words of a remote command are fixed (see remote_root), so the filter is one single-quoted
# word and the names are filtered here. kubectl prints nothing, with exit code 0, when no pod is left (the pods of a job can be deleted).
printf '\n== logs of the failed jobs of the namespace shop\n'
jobs_path='{range .items[*]}{.metadata.name}{" "}{.status.conditions[?(@.type=="Failed")].status}{"\n"}{end}'
if jobs="$(remote_root k3s kubectl -n shop get jobs -o "jsonpath='$jobs_path'")"; then
  failed_jobs="$(printf '%s\n' "$jobs" | awk '$2 == "True" {print $1}')"
  if [ -z "$failed_jobs" ]; then
    echo "no failed jobs"
  fi
  for job in $failed_jobs; do
    case "$job" in
      *[!a-z0-9.-]*) echo "status: skipped a job with an unexpected name" >&2; failed=1; continue ;;
    esac
    printf '\n== log of the failed job %s\n' "$job"
    if logs="$(remote_root k3s kubectl -n shop logs -l "job-name=$job" --all-containers --prefix --ignore-errors --tail=100)"; then
      if [ -n "$logs" ]; then
        printf '%s\n' "$logs"
      else
        echo "no pods of the job $job left; the logs of the pods are in Grafana Cloud (Explore, namespace shop)"
      fi
    else
      # kubectl still exits with a code other than 0 when it read something: what it printed before is not lost.
      [ -z "$logs" ] || printf '%s\n' "$logs"
      echo "status: could not read log of the failed job $job" >&2
      failed=1
    fi
  done
else
  echo "status: could not read the failed jobs" >&2
  failed=1
fi

printf '\n== demo data (policy public-entry, job demo-data-run, active jobs, secret of the photo pool, job initialize)\n'
selectors_path='{.spec.podSelector}{"\n"}{.metadata.annotations.shop/open-selector}'
if selectors="$(remote_root k3s kubectl -n shop get networkpolicy public-entry -o "jsonpath='$selectors_path'")"; then
  current="$(printf '%s\n' "$selectors" | sed -n 1p)" open_selector="$(printf '%s\n' "$selectors" | sed -n 2p)"
  if [ "$current" = '{"matchLabels":{"shop/closed":"true"}}' ]; then
    echo "shop: closed (the podSelector of NetworkPolicy public-entry selects no pod; the API and the store answer 502)"
  elif [ -n "$open_selector" ] && [ "$current" = "$open_selector" ]; then
    echo "shop: open (public-entry has its open selector)"
  else
    echo "status: the podSelector of public-entry is neither closed nor open: $current" >&2
    failed=1
  fi
else
  echo "status: could not read the NetworkPolicy public-entry" >&2
  failed=1
fi
# Every Job with the types of its true conditions (Complete, Failed; none while it runs), one per line.
states_path='{range .items[*]}{.metadata.name}{" "}{.status.conditions[?(@.status=="True")].type}{"\n"}{end}'
if states="$(remote_root k3s kubectl -n shop get jobs -o "jsonpath='$states_path'")"; then
  states="$(printf '%s\n' "$states" | tr -d '\000-\011\013-\037\177')"
  printf '%s\n' "$states" | awk '
    $1 == "demo-data-run" { run = "running"; for (i = 2; i <= NF; i++) if ($i == "Complete" || $i == "Failed") run = $i }
    NF { done = 0; for (i = 2; i <= NF; i++) if ($i == "Complete" || $i == "Failed") done = 1; if (!done) active = active " " $1 }
    END {
      print "demo-data-run: " (run == "" ? "none (no run, or its Job is older than 24 h)" : run)
      print "active jobs:" (active == "" ? " none" : active)
    }'
else
  echo "status: could not read the states of the jobs" >&2
  failed=1
fi
secret_path='{.spec.jobTemplate.spec.template.spec.containers[0].env[?(@.name=="DEMO_PHOTOS_ENDPOINT")].valueFrom.secretKeyRef.name}'
if ! secret="$(remote_root k3s kubectl -n shop get cronjob demo-data --ignore-not-found -o "jsonpath='$secret_path'")"; then
  echo "status: could not read the Secret of the photo pool (the CronJob demo-data)" >&2
  failed=1
elif [ -z "$secret" ]; then
  echo "the CronJob demo-data reads no Secret of the photo pool"
elif ! printf '%s' "$secret" | grep -Eqx '[a-z0-9.-]+'; then
  echo "status: skipped a Secret of the photo pool with an unexpected name" >&2
  failed=1
elif ! left="$(remote_root k3s kubectl -n shop get secret "$secret" --ignore-not-found -o name)"; then
  echo "status: could not read the Secret of the photo pool $secret" >&2
  failed=1
elif [ -n "$left" ]; then
  echo "the Secret $secret of the photo pool: LEFT (the next make generate replaces it and deletes it)"
else
  echo "the Secret $secret of the photo pool: none"
fi
# The newest Job initialize (listed by the time of creation, so the last name) and the last line of its log: the container is named,
# because the init containers that wait for the rollouts have logs too.
init_path='{range .items[*]}{.metadata.name}{"\n"}{end}'
if init_jobs="$(remote_root k3s kubectl -n shop get jobs -l app.kubernetes.io/name=initialize --sort-by=.metadata.creationTimestamp -o "jsonpath='$init_path'")"; then
  init_job="$(printf '%s\n' "$init_jobs" | sed '/^$/d' | tail -n 1)"
  case "$init_job" in
    "") echo "no job initialize in the namespace shop" ;;
    *[!a-z0-9.-]*) echo "status: skipped a job initialize with an unexpected name" >&2; failed=1 ;;
    *)
      if init_log="$(remote_root k3s kubectl -n shop logs -l "job-name=$init_job" --container=initialize --tail=1)"; then
        if [ -n "$init_log" ]; then
          echo "last line of the log of the job $init_job:"
          printf '%s\n' "$init_log" | tail -n 1
        else
          echo "no pods of the job $init_job left; the logs of the pods are in Grafana Cloud (Explore, namespace shop)"
        fi
      else
        echo "status: could not read the log of the job $init_job" >&2
        failed=1
      fi ;;
  esac
else
  echo "status: could not read the jobs initialize" >&2
  failed=1
fi

# The test accounts of the panel: enabled only during a window of measurement.
printf '\n== test accounts of the panel (enabled only during a window of measurement)\n'
if accounts="$(remote_root k3s kubectl -n shop exec -i deploy/keycloak -c keycloak -- sh -s -- status < "$here/test-accounts-keycloak.sh")"; then
  accounts="$(printf '%s\n' "$accounts" | grep -E '^test-[a-z]+ enabled=(true|false)$' || true)"
  if [ -z "$accounts" ]; then
    echo "status: could not read the test accounts of the panel" >&2
    failed=1
  else
    printf '%s\n' "$accounts"
  fi
else
  echo "status: could not read the test accounts of the panel" >&2
  failed=1
fi

# The demo traffic simulator: suspended only during a window of measurement (make demo-traffic ON=0); Argo CD ignores the field,
# so nothing else shows a suspension left behind.
printf '\n== demo traffic simulator (suspended only during a window of measurement)\n'
if suspend="$(remote_root k3s kubectl -n shop get cronjob demo-traffic --ignore-not-found -o "jsonpath='{.metadata.name}/{.spec.suspend}'")"; then
  case "$suspend" in
    "") echo "demo-traffic: no CronJob (demoTraffic.enabled is false)" ;;
    demo-traffic/true) echo "demo-traffic: SUSPENDED (resume after the window: make -C infra/k8s demo-traffic ON=1)" ;;
    *) echo "demo-traffic: running" ;;
  esac
else
  echo "status: could not read the CronJob demo-traffic" >&2
  failed=1
fi
exit "$failed"
