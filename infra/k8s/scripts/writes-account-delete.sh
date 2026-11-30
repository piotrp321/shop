#!/bin/sh
# Deletes the temporary client perf-writes of make writes WRITES_AUTH=account from the realm backoffice (scripts/writes-account.sh),
# when the run could not do it itself (a kept Job, a lost connection): make -C infra/k8s writes-account-delete KUBE_DIR=<directory>.
# No error when there is no such client; changes nothing else.
#
#   KUBE_DIR (required)   the directory with the kubeconfig (file 'config') of the cluster; KUBE_NETWORK, KUBE_NAMESPACE=shop
#
# Exit code: 0 there is no client perf-writes any more; 1 not confirmed; 2 wrong arguments.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../../.." && pwd)"
. "$here/tools.sh"
. "$here/shop-closed.sh"
. "$here/writes-account.sh"

[ -n "${KUBE_DIR:-}" ] || { echo "writes-account-delete: set KUBE_DIR (the kubeconfig of the cluster)" >&2; exit 2; }
[ -f "$KUBE_DIR/config" ] || { echo "writes-account-delete: no kubeconfig at $KUBE_DIR/config" >&2; exit 1; }
KUBE_NETWORK="${KUBE_NETWORK:-host}"
namespace="${KUBE_NAMESPACE:-shop}"
secret=perf-writes-token
: "$repo" "$namespace"
kc delete secret "$secret" --ignore-not-found > /dev/null 2>&1 < /dev/null || true
account_delete
