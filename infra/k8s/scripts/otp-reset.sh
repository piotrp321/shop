#!/bin/sh
# The reset of the TOTP of one account of the panel when the panel cannot do it (the only administrator lost the phone):
# `make -C infra/k8s otp-reset LOGIN=<login>`. Says what it will do and goes on only after the word `tak` on the standard
# input; then runs otp-reset-keycloak.sh in the Keycloak container (kubectl exec), which removes the OTP credentials of
# the user in the realm backoffice and ends its sessions (docs/features/admin-totp/spec.md).
#
# Usage: otp-reset.sh <login>
# Environment: KUBE_DIR (required: the directory with the kubeconfig `config` of the cluster), KUBE_NETWORK (the Docker
# network kubectl runs on, default host), KUBE_NAMESPACE (default shop).
# Exit codes: 0 done; 1 not confirmed or a failure; 2 bad arguments or no KUBE_DIR; 3 no such user.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

login="${1:-}"
usage() {
  echo "otp-reset: $1" >&2
  echo "otp-reset: usage: make -C infra/k8s otp-reset LOGIN=<login>" >&2
  exit 2
}
[ -n "$login" ] || usage "LOGIN is required"
case "$login" in
  -* | *[!a-z0-9._-]*) usage "LOGIN may have only lower-case letters, digits, '.', '_' and '-', and not start with '-'" ;;
esac

if [ -z "${KUBE_DIR:-}" ]; then
  echo "otp-reset: set KUBE_DIR to the directory with the kubeconfig (file 'config') of the cluster" >&2
  exit 2
fi
KUBE_NETWORK="${KUBE_NETWORK:-host}"
namespace="${KUBE_NAMESPACE:-shop}"
if [ ! -f "$KUBE_DIR/config" ]; then
  echo "otp-reset: no kubeconfig at $KUBE_DIR/config (set KUBE_DIR)" >&2
  exit 1
fi

cat <<EOT
otp-reset: in the Keycloak of the namespace $namespace of the cluster of $KUBE_DIR/config:
  - removes the OTP credentials of the user $login of the realm backoffice and ends its sessions;
  - the exemption from TOTP and the other credentials stay; without the exemption the account sets up TOTP
    at its next login.
EOT
printf 'otp-reset: type tak to go on: '
answer=""
read -r answer || true
echo
if [ "$answer" != tak ]; then
  echo "otp-reset: not confirmed (no 'tak'), nothing changed" >&2
  exit 1
fi

status=0
kubectl -n "$namespace" exec -i deploy/keycloak -c keycloak -- sh -s -- "$login" < "$here/otp-reset-keycloak.sh" || status=$?
exit "$status"
