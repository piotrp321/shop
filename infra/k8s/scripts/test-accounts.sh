#!/bin/sh
# The test accounts of the panel in the cluster (docs/features/admin-totp/spec.md, T12): `make -C infra/k8s test-accounts
# ON=1|0 [ROTATE=1]`. ON=1 enables test-admin, test-support, test-warehouse and test-marketing of the realm backoffice, ON=0
# disables them and ends their sessions; both change nothing else and may run again. ROTATE=1 first sets the password of
# each to PANEL_TEST_PASSWORD of the Secret shop-secrets (after a new value was sealed and deployed); it says what it will do
# and goes on only after the word `tak` on the standard input. The password goes to the Keycloak container on the standard
# input of kubectl exec, never in an argument, and is never printed. The work is done by test-accounts-keycloak.sh in the
# Keycloak container: an account that is missing or outside the group panel-test-accounts changes nothing (exit 3).
#
# Usage: test-accounts.sh <1|0> [1]
# Environment: KUBE_DIR (required: the directory with the kubeconfig `config` of the cluster), KUBE_NETWORK (the Docker
# network kubectl runs on, default host), KUBE_NAMESPACE (default shop).
# Exit codes: 0 done; 1 not confirmed or a failure; 2 bad arguments or no KUBE_DIR; 3 a test account missing or outside the group.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

usage() {
  echo "test-accounts: $1" >&2
  echo "test-accounts: usage: make -C infra/k8s test-accounts ON=1|0 [ROTATE=1]" >&2
  exit 2
}
case "${1:-}" in
  1) mode=on ;;
  0) mode=off ;;
  *) usage "ON must be 1 or 0" ;;
esac
case "${2:-}" in
  "" | 0) rotate="" ;;
  1) rotate=1 ;;
  *) usage "ROTATE must be 1 or empty" ;;
esac

if [ -z "${KUBE_DIR:-}" ]; then
  echo "test-accounts: set KUBE_DIR to the directory with the kubeconfig (file 'config') of the cluster" >&2
  exit 2
fi
KUBE_NETWORK="${KUBE_NETWORK:-host}"
namespace="${KUBE_NAMESPACE:-shop}"
if [ ! -f "$KUBE_DIR/config" ]; then
  echo "test-accounts: no kubeconfig at $KUBE_DIR/config (set KUBE_DIR)" >&2
  exit 1
fi

# The first line of what the Keycloak container runs: the password, when it is set.
prefix=""
if [ -n "$rotate" ]; then
  cat <<EOT
test-accounts: in the Keycloak of the namespace $namespace of the cluster of $KUBE_DIR/config:
  - sets PANEL_TEST_PASSWORD of the Secret shop-secrets as the password of the test accounts of the panel
    (the password history of the realm rejects a value they had before), then $( [ "$mode" = on ] && echo enables them || echo disables them and ends their sessions ).
EOT
  printf 'test-accounts: type tak to go on: '
  answer=""
  read -r answer || true
  echo
  if [ "$answer" != tak ]; then
    echo "test-accounts: not confirmed (no 'tak'), nothing changed" >&2
    exit 1
  fi
  encoded="$(kubectl -n "$namespace" get secret shop-secrets -o 'jsonpath={.data.PANEL_TEST_PASSWORD}')"
  password="$(printf '%s' "$encoded" | base64 -d)"
  case "$password" in
    "" | *[!A-Za-z0-9._~-]*)
      echo "test-accounts: PANEL_TEST_PASSWORD of the Secret shop-secrets is empty or has other characters than letters, digits and ._~-: nothing changed" >&2
      exit 1
      ;;
  esac
  prefix="password='$password'"
fi

status=0
{ [ -z "$prefix" ] || printf '%s\n' "$prefix"; cat "$here/test-accounts-keycloak.sh"; } \
  | kubectl -n "$namespace" exec -i deploy/keycloak -c keycloak -- sh -s -- "$mode" || status=$?
exit "$status"
