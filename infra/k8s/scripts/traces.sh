#!/bin/sh
# The sample rate of the traces of Sentry on the server without a deployment (docs/features/sentry/spec.md, P4): make -C infra/k8s
# traces RATE=0.05 sets SENTRY_TRACES_SAMPLE_RATE of the HTTP API, the store, the panel and the console CronJobs of the API; RATE=0
# takes the variable away again, which is the state of the chart at sentry.tracesSampleRate 0 (environments/prod/values.yaml):
# the store takes any value of the variable, 0 too, as traces on (charts/shop/templates/_helpers.tpl, shop.sentryEnv), so 0 is
# never written.
#
# What changes: the container of each workload that has SENTRY_DSN (a workload without a DSN has Sentry off and is skipped):
# Deployments api, store, store-checkout and admin (a new revision, rolled out replica by replica, which the script waits for)
# and CronJobs order-expiry, sitemap-generate, cart-purge-expired and transfers-purge (from their next run). The workers stay as
# they are: messenger:consume is not traced (config/packages/sentry.yaml), and neither is demo-traffic:run. The panel reads the
# variable when its container starts (apps/admin/docker/40-admin-config.sh), so no build of its image is needed.
#
# How long: Argo CD has no selfHeal for the application shop (argocd/apps/shop.yaml), so the change stays, like the replicas of
# make profiler, until the next deployment, which brings the rate of the chart back. The application shows OutOfSync meanwhile.
# The traces cost CPU and the span quota of the plan (5 million a month for the organization): a diagnostic window has a rate
# from 0.02 to 0.05, never 1, and ends with RATE=0; no acceptance run has traces on. It changes the cluster (a rollout of the
# applications), so the agent runs it only after the consent of the user in the conversation that names the operation and the host.
#
# Environment: KUBECONFIG (default ~/.kube/config), KUBE_NETWORK (host), KUBE_NAMESPACE (shop), TRACES_TIMEOUT (300 s per rollout).
# Exit codes: 0 done; 1 failure (the cluster cannot be read, a rollout did not end in time, no workload has a DSN); 2 wrong arguments.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

rate="${1:-}"
case "$rate" in
  0 | 1 | 1.0 | 0.[0-9] | 0.[0-9][0-9] | 0.[0-9][0-9][0-9] | 0.[0-9][0-9][0-9][0-9]) ;;
  *) echo "traces: RATE is a number from 0 to 1 with at most 4 decimals (0 takes the traces away), got '$rate'" >&2; exit 2 ;;
esac
case "$rate" in 0.0 | 0.00 | 0.000 | 0.0000) rate=0 ;; esac
timeout="${TRACES_TIMEOUT:-300}"
case "$timeout" in "" | *[!0-9]* | 0*) echo "traces: TRACES_TIMEOUT is not a positive number: $timeout" >&2; exit 2 ;; esac
require_kubeconfig traces
namespace="${KUBE_NAMESPACE:-shop}"

if [ "$rate" = 0 ]; then setting=SENTRY_TRACES_SAMPLE_RATE-; else setting="SENTRY_TRACES_SAMPLE_RATE=$rate"; fi
changed=0
rollouts=
for workload in deployment/api deployment/store deployment/store-checkout deployment/admin \
  cronjob/order-expiry cronjob/sitemap-generate cronjob/cart-purge-expired cronjob/transfers-purge; do
  case "$workload" in
    cronjob/*) spec='.spec.jobTemplate.spec.template.spec' ;;
    *) spec='.spec.template.spec' ;;
  esac
  # One line per container: its name, then the names of its variables, each followed by a comma.
  containers="$(kubectl -n "$namespace" get "$workload" --ignore-not-found \
    -o "jsonpath={range $spec.containers[*]}{.name}{\" ,\"}{range .env[*]}{.name}{\",\"}{end}{\"\\n\"}{end}" < /dev/null)" ||
    { echo "traces: cannot read $workload; nothing more changed" >&2; exit 1; }
  if [ -z "$containers" ]; then
    echo "traces: $workload does not exist; skipped"
    continue
  fi
  with_dsn="$(printf '%s\n' "$containers" | awk '/,SENTRY_DSN,/ { print $1 }')"
  if [ -z "$with_dsn" ]; then
    echo "traces: $workload has no SENTRY_DSN (Sentry is off there); skipped"
    continue
  fi
  for container in $with_dsn; do
    kubectl -n "$namespace" set env "$workload" -c "$container" "$setting" < /dev/null
  done
  changed=$((changed + 1))
  case "$workload" in deployment/*) rollouts="$rollouts $workload" ;; esac
done
if [ "$changed" = 0 ]; then
  echo "traces: no workload has SENTRY_DSN, so there is nothing to trace (sentry.dsn of the environment is empty)" >&2
  exit 1
fi
for workload in $rollouts; do
  kubectl -n "$namespace" rollout status "$workload" --timeout="${timeout}s" < /dev/null ||
    { echo "traces: $workload did not roll out in ${timeout}s" >&2; exit 1; }
done
if [ "$rate" = 0 ]; then
  echo "traces: off, as in the chart (a deployment keeps it so)"
else
  echo "traces: rate $rate until the next deployment; take it back at the end of the window: make -C infra/k8s traces RATE=0"
fi
