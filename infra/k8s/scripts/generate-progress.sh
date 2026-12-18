#!/bin/sh
# The progress of the generator on the server, refreshed every GENERATE_PROGRESS_POLL seconds until Ctrl-C:
# make -C infra/k8s generate-progress [GENERATE_PROGRESS_ONCE=1]. Reads only: the Job demo-data-run, the steps of its log (UTC), the
# progress line of the step that is running (the rebuild of the search index logs batches and documents), worker-indexing and
# the load of the node. The time in the header is Polish (Europe/Warsaw).
# Environment: KUBECONFIG (default ~/.kube/config), KUBE_NETWORK (host), KUBE_NAMESPACE (shop), GENERATE_PROGRESS_POLL (30),
# GENERATE_PROGRESS_ONCE (empty or 1: print once and exit).
# Exit codes: 0 done (once) or stopped; 2 wrong arguments or environment.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

require_kubeconfig generate-progress
namespace="${KUBE_NAMESPACE:-shop}"
poll="${GENERATE_PROGRESS_POLL:-30}"
case "$poll" in "" | *[!0-9]* | 0*) echo "generate-progress: GENERATE_PROGRESS_POLL is not a positive number: $poll" >&2; exit 2 ;; esac
case "${GENERATE_PROGRESS_ONCE:-}" in "" | 1) ;; *) echo "generate-progress: GENERATE_PROGRESS_ONCE is empty or 1" >&2; exit 2 ;; esac
trap 'exit 0' INT TERM

while :; do
  log="$(kubectl -n "$namespace" logs job/demo-data-run 2> /dev/null || true)"
  [ -n "${GENERATE_PROGRESS_ONCE:-}" ] || printf '\033[2J\033[H'
  echo "generator, $(TZ=Europe/Warsaw date '+%H:%M:%S') (Polish time)"
  echo
  kubectl -n "$namespace" get job demo-data-run --no-headers 2> /dev/null || echo "no Job demo-data-run"
  echo
  printf '%s\n' "$log" | grep -E '^\[generate-demo ' | tail -8
  echo
  printf '%s\n' "$log" | tail -n 1 | cut -c1-160
  kubectl -n "$namespace" get deployment worker-indexing --no-headers 2> /dev/null || true
  kubectl top nodes --no-headers 2> /dev/null || true
  [ -z "${GENERATE_PROGRESS_ONCE:-}" ] || exit 0
  sleep "$poll"
done
