#!/bin/sh
# Opens the shop: deletes the NetworkPolicy shop-closed (if it is there) and checks with the probe that the public addresses answer:
# make -C infra/k8s open GENERATE_PROBE_URL='<url> ...' [GENERATE_PROBE_HOST='<host> ...'] KUBE_DIR=<directory>. It has no
# precondition: no Job, no data and no index is looked at, so it works whatever a make generate left, and it is idempotent (an open
# shop has no rule to delete). Only after the consent of the user in the conversation that names the operation and the host.
#
# Environment: GENERATE_PROBE_URL (the public addresses of the shop, separated by spaces), GENERATE_PROBE_HOST (their Host headers, one
# per address; empty: none), KUBE_DIR (required), KUBE_NETWORK (host), KUBE_NAMESPACE (shop), GENERATE_OPEN_WAIT (300),
# GENERATE_PROBE_POLL (5), seconds.
#
# Exit codes: 0 open; 1 the rule could not be deleted or the probe does not say open; 2 wrong arguments or environment.
set -eu
set -f

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"
# shellcheck source=shop-closed.sh
. "$here/shop-closed.sh"

usage() {
  printf 'open: %s\n' "$1" >&2
  echo "open: usage: make -C infra/k8s open GENERATE_PROBE_URL='<url> ...' [GENERATE_PROBE_HOST='<host> ...'] KUBE_DIR=<directory>" >&2
  exit 2
}

read_environment
read_probe_environment
exec < /dev/null

kc delete networkpolicy shop-closed --ignore-not-found > /dev/null || {
  echo "open: FAILED: the NetworkPolicy shop-closed could not be deleted (make status shows the state of the shop)" >&2
  exit 1
}
probe open "$open_wait" || {
  echo "open: the rule shop-closed is gone, but the probe does not say open in $open_wait s: $probe_report (make open again)" >&2
  exit 1
}
echo "open: the shop is open: $probe_report"
