#!/bin/sh
# TOTP off for one account of the panel, for tests and measurements: `make -C infra/k8s otp-remove LOGIN=<login>`. Says
# what it will do and goes on only after the word `tak` on the standard input; then runs otp-remove-keycloak.sh in the
# Keycloak container (kubectl exec), which removes the pending action CONFIGURE_TOTP and the OTP credentials of the user in
# the realm backoffice. It refuses without changes unless the chart has keycloak.backofficeOtp: conditional or off.
#
# Usage: otp-remove.sh <login>
# Environment: KUBE_DIR (required: the directory with the kubeconfig `config` of the cluster), KUBE_NETWORK (the Docker
# network kubectl runs on, default host), KUBE_NAMESPACE (default shop).
# Exit codes: 0 done; 1 not confirmed or a failure; 2 bad arguments or no KUBE_DIR; 3 no such user; 4 the realm requires TOTP.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

login="${1:-}"
usage() {
  echo "otp-remove: $1" >&2
  echo "otp-remove: usage: make -C infra/k8s otp-remove LOGIN=<login>" >&2
  exit 2
}
[ -n "$login" ] || usage "LOGIN is required"
case "$login" in
  -* | *[!a-z0-9._-]*) usage "LOGIN may have only lower-case letters, digits, '.', '_' and '-', and not start with '-'" ;;
esac

if [ -z "${KUBE_DIR:-}" ]; then
  echo "otp-remove: set KUBE_DIR to the directory with the kubeconfig (file 'config') of the cluster" >&2
  exit 2
fi
KUBE_NETWORK="${KUBE_NETWORK:-host}"
namespace="${KUBE_NAMESPACE:-shop}"
if [ ! -f "$KUBE_DIR/config" ]; then
  echo "otp-remove: no kubeconfig at $KUBE_DIR/config (set KUBE_DIR)" >&2
  exit 1
fi

cat <<EOT
otp-remove: in the Keycloak of the namespace $namespace of the cluster of $KUBE_DIR/config:
  - removes the pending action CONFIGURE_TOTP (other required actions stay) and the OTP credentials of the user $login
    of the realm backoffice: the account then logs in with the password only;
  - refuses without changes unless the realm has keycloak.backofficeOtp: conditional or off.
  TOTP comes back with keycloak.backofficeOtp: required (set up at the next login of the account).
EOT
printf 'otp-remove: type tak to go on: '
answer=""
read -r answer || true
echo
if [ "$answer" != tak ]; then
  echo "otp-remove: not confirmed (no 'tak'), nothing changed" >&2
  exit 1
fi

status=0
kubectl -n "$namespace" exec -i deploy/keycloak -c keycloak -- sh -s -- "$login" < "$here/otp-remove-keycloak.sh" || status=$?
exit "$status"
