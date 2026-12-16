#!/bin/sh
# Opens the shop: switches the podSelector of the NetworkPolicy public-entry back to its open selector (open_shop of
# scripts/shop-closed.sh) and checks with the probe that the public addresses answer:
# make -C infra/k8s open GENERATE_PROBE_URL='<url> ...' [GENERATE_PROBE_HOST='<host> ...']. It has no
# precondition: no Job, no data and no index is looked at, so it works whatever a make generate left, and it is idempotent (an open
# shop is patched to the same selector). Only after the consent of the user in the conversation that names the operation and the host.
#
# Environment: GENERATE_PROBE_URL (the public addresses of the shop, separated by spaces), GENERATE_PROBE_HOST (their Host headers, one
# per address; empty: none), KUBECONFIG (default ~/.kube/config), KUBE_NETWORK (host), KUBE_NAMESPACE (shop), GENERATE_OPEN_WAIT (300),
# GENERATE_PROBE_POLL (5), seconds.
#
# Exit codes: 0 open; 1 the policy could not be switched or the probe does not say open; 2 wrong arguments or environment.
set -eu
set -f

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"
# shellcheck source=shop-closed.sh
. "$here/shop-closed.sh"

usage() {
  printf 'open: %s\n' "$1" >&2
  echo "open: usage: make -C infra/k8s open GENERATE_PROBE_URL='<url> ...' [GENERATE_PROBE_HOST='<host> ...']" >&2
  exit 2
}

read_environment
read_probe_environment
exec < /dev/null

open_shop || {
  echo "open: FAILED: the NetworkPolicy public-entry could not be switched (make status shows the state of the shop)" >&2
  exit 1
}
probe open "$open_wait" || {
  echo "open: the policy is switched, but the probe does not say open in $open_wait s: $probe_report (make open again)" >&2
  exit 1
}
echo "open: the shop is open: $probe_report"
