#!/bin/sh
# A panel session of the test account test-admin of the cluster for the tools run from the host against it (load/writes.sh,
# requests to the API while profiling): `make -C infra/k8s staff-token TOKEN_FILE=<file outside the repository>`. Logs the
# account in with e2e/support/kc_login.py (--json: access and refresh token, the token endpoint; the tools renew it) and writes
# the session to TOKEN_FILE with mode 0600. The password is PANEL_TEST_PASSWORD of the Secret shop-secrets: it is read into a
# variable of this process and given to the login by the name STAFF_PASSWORD, never in an argument, the output or a file. The
# addresses of Keycloak and of the panel are those of the Deployment api (KEYCLOAK_PUBLIC_URL, ADMIN_URL). The account must be
# enabled (make test-accounts ON=1: the window of the measurement), else Keycloak refuses the login and nothing is written.
#
# Usage: TOKEN_FILE=<file> staff-token.sh
# Environment: TOKEN_FILE (required, outside the repository), KUBE_DIR (required: the directory with the kubeconfig `config` of the
# cluster), KUBE_NETWORK (the Docker network kubectl runs on, default host), KUBE_NAMESPACE (default shop).
# Exit codes: 0 written; 1 a failure (nothing written); 2 bad arguments or no KUBE_DIR.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../../.." && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

fail() { echo "staff-token: $1" >&2; exit "${2:-1}"; }

[ -n "${TOKEN_FILE:-}" ] || fail "set TOKEN_FILE to a file outside the repository (the session of test-admin)" 2
[ -n "${KUBE_DIR:-}" ] || fail "set KUBE_DIR to the directory with the kubeconfig (file 'config') of the cluster" 2
[ -f "$KUBE_DIR/config" ] || fail "no kubeconfig at $KUBE_DIR/config (set KUBE_DIR)"
KUBE_NETWORK="${KUBE_NETWORK:-host}"
namespace="${KUBE_NAMESPACE:-shop}"
target_dir="$(cd "$(dirname "$TOKEN_FILE")" 2> /dev/null && pwd)" || fail "the directory of TOKEN_FILE does not exist: $TOKEN_FILE" 2
case "$target_dir/" in "$repo"/*) fail "TOKEN_FILE must be outside the repository: $TOKEN_FILE" 2 ;; esac
target="$target_dir/$(basename "$TOKEN_FILE")"

api_env() {
  kubectl -n "$namespace" get deployment api -o "jsonpath={.spec.template.spec.containers[0].env[?(@.name==\"$1\")].value}" < /dev/null
}
keycloak="$(api_env KEYCLOAK_PUBLIC_URL)" || fail "cannot read the Deployment api of the namespace $namespace"
admin="$(api_env ADMIN_URL)" || fail "cannot read the Deployment api of the namespace $namespace"
for url in "$keycloak" "$admin"; do
  case "$url" in http://?* | https://?*) ;; *) fail "the Deployment api has no http(s) KEYCLOAK_PUBLIC_URL and ADMIN_URL" ;; esac
done
encoded="$(kubectl -n "$namespace" get secret shop-secrets -o 'jsonpath={.data.PANEL_TEST_PASSWORD}' < /dev/null)" ||
  fail "cannot read the Secret shop-secrets of the namespace $namespace"
STAFF_PASSWORD="$(printf '%s' "$encoded" | base64 -d)" || fail "PANEL_TEST_PASSWORD of the Secret shop-secrets is no base64"
[ -n "$STAFF_PASSWORD" ] || fail "the Secret shop-secrets has no PANEL_TEST_PASSWORD"
export STAFF_PASSWORD

# The session goes to a temporary file next to the target, which replaces it only after a whole login.
umask 077
partial="$(mktemp "$target.XXXXXX")" || fail "cannot create a file next to $target"
trap 'rm -f "$partial"' EXIT
trap 'exit 130' INT TERM
python3 -I "$repo/e2e/support/kc_login.py" staff --json --account test-admin --keycloak "$keycloak" --admin "$admin" > "$partial" ||
  fail "test-admin could not log in at $keycloak (enabled with make test-accounts ON=1?); nothing written"
mv "$partial" "$target"
echo "staff-token: the session of test-admin is in $target (mode 0600); renewed by the tools, it ends with make test-accounts ON=0"
