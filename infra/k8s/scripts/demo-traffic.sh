#!/bin/sh
# The switch of the demo traffic for a window of measurement (docs/features/demo-traffic/spec.md, W8): `make -C infra/k8s
# demo-traffic ON=0|1`. ON=0 suspends the CronJob demo-traffic and waits until its running Job (at most activeDeadlineSeconds,
# 600 s) has ended, so no simulated order, payment or step lands in the measurement; ON=1 resumes it. Both change nothing else
# and may run again. The CronJob exists only with demoTraffic.enabled; without it there is nothing to switch (exit 0). A deployment
# keeps the switch (ignoreDifferences of /spec/suspend in argocd/apps/shop.yaml); make measure refuses while the CronJob is not
# suspended.
#
# Usage: demo-traffic.sh <1|0>
# Environment: KUBECONFIG (default ~/.kube/config), KUBE_NETWORK (the Docker network kubectl runs on, default host),
# KUBE_NAMESPACE (default shop), DEMO_TRAFFIC_TIMEOUT (seconds to wait for the running Job, default 660).
# Exit codes: 0 done; 1 a failure (the cluster cannot be read, the running Job did not end in time); 2 bad arguments or no
# kubeconfig.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

case "${1:-}" in
  1) suspend=false ;;
  0) suspend=true ;;
  *) echo "demo-traffic: ON must be 1 or 0" >&2; echo "demo-traffic: usage: make -C infra/k8s demo-traffic ON=1|0" >&2; exit 2 ;;
esac
timeout="${DEMO_TRAFFIC_TIMEOUT:-660}"
case "$timeout" in "" | *[!0-9]* | 0*) echo "demo-traffic: DEMO_TRAFFIC_TIMEOUT is not a positive number: $timeout" >&2; exit 2 ;; esac
namespace="${KUBE_NAMESPACE:-shop}"
require_kubeconfig demo-traffic

found="$(kubectl -n "$namespace" get cronjob demo-traffic --ignore-not-found -o name < /dev/null)" ||
  { echo "demo-traffic: cannot read the CronJobs of the namespace $namespace; nothing changed" >&2; exit 1; }
if [ -z "$found" ]; then
  echo "demo-traffic: no CronJob demo-traffic in the namespace $namespace (demoTraffic.enabled is off); nothing to switch"
  exit 0
fi
kubectl -n "$namespace" patch cronjob demo-traffic --type merge -p "{\"spec\":{\"suspend\":$suspend}}" < /dev/null
if [ "$suspend" = false ]; then
  echo "demo-traffic: resumed; the next run starts at the next time of its schedule"
  exit 0
fi
waited=0
while :; do
  running="$(kubectl -n "$namespace" get cronjob demo-traffic -o 'jsonpath={.status.active[*].name}' < /dev/null)" ||
    { echo "demo-traffic: suspended, but its running Job cannot be read" >&2; exit 1; }
  [ -n "$running" ] || break
  if [ "$waited" -ge "$timeout" ]; then
    echo "demo-traffic: suspended, but the Job $running still runs after ${timeout}s" >&2
    exit 1
  fi
  [ "$waited" -gt 0 ] || echo "demo-traffic: suspended; waiting for the running Job $running to end"
  sleep 10
  waited=$((waited + 10))
done
echo "demo-traffic: suspended, no run in progress; resume it at the end of the window: make -C infra/k8s demo-traffic ON=1"
