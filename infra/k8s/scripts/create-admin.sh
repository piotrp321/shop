#!/bin/sh
# The first administrator of the panel: `make -C infra/k8s create-admin LOGIN=<login> EMAIL=<email>`. Says what it will
# do, then runs create-admin-keycloak.sh in the Keycloak
# container (kubectl exec), which creates the user in the realm backoffice with the role admin and no password and sends
# the e-mail to set the password (link valid 12 h). The password is set by the administrator in the browser and TOTP at
# the login, as the global requirement says; this script never sees, asks for or prints a secret.
#
# Usage: create-admin.sh <login> <email>
# Environment: KUBECONFIG (default ~/.kube/config), KUBE_NETWORK (the Docker network kubectl runs on, default
# host), KUBE_NAMESPACE (default shop).
# Exit codes: 0 done; 1 a failure; 2 bad arguments or no kubeconfig; 3 the login or the e-mail exists.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

login="${1:-}"
email="${2:-}"
usage() {
  echo "create-admin: $1" >&2
  echo "create-admin: usage: make -C infra/k8s create-admin LOGIN=<login> EMAIL=<email>" >&2
  exit 2
}
[ -n "$login" ] && [ -n "$email" ] || usage "LOGIN and EMAIL are required"
# Keycloak keeps logins in lower case; a login that it would change, or one that looks like an option, is refused.
case "$login" in
  -* | *[!a-z0-9._-]*) usage "LOGIN may have only lower-case letters, digits, '.', '_' and '-', and not start with '-'" ;;
esac
case "$email" in
  -* | *[[:space:]]* | *@*@* | @* | *@ | *@*.) usage "EMAIL '$email' is not an e-mail address" ;;
  *@*.*) ;;
  *) usage "EMAIL '$email' is not an e-mail address" ;;
esac

namespace="${KUBE_NAMESPACE:-shop}"
require_kubeconfig create-admin

cat <<EOF
create-admin: in the Keycloak of the namespace $namespace of the cluster of $KUBECONFIG:
  - creates the user $login with the e-mail $email in the realm backoffice, with the role admin and no password;
  - sends to $email an e-mail with the action UPDATE_PASSWORD (the link is valid 12 h); TOTP is set at the login.
  An existing login or e-mail stops it without changes.
EOF

status=0
kubectl -n "$namespace" exec -i deploy/keycloak -c keycloak -- sh -s -- "$login" "$email" < "$here/create-admin-keycloak.sh" \
  || status=$?
exit "$status"
