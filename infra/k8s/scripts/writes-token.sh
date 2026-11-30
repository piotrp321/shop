#!/bin/sh
# The refresh token of a panel session for make writes (docs/features/perf-writes/spec.md, D1 and R3), run by the owner in their
# own terminal: make -C infra/k8s writes-token KUBE_DIR=<directory>. The agent never runs it: the owner types the login, the password
# and the current one-time code of their account.
#
# Deletes the Secret perf-writes-token of an earlier run, then starts a pod of the image python of tools.sh (load/panel_token.py in a
# ConfigMap, no token of the Kubernetes API, no service links) that waits until Keycloak answers from inside the namespace, and asks
# for the three lines with the echo of the terminal off. They go from the terminal straight to the standard input of panel_token.py in
# the pod (kubectl exec -i): never to an argument, a variable, a file or a log. panel_token.py logs in through http://keycloak:8080
# with the Host of the public address of Keycloak (KEYCLOAK_PUBLIC_URL of the Deployment api; the redirect of the client is its
# ADMIN_URL), so the shop stays closed, and prints the refresh token alone, which goes by a pipe into
# kubectl create secret generic perf-writes-token. A failed login deletes the Secret. The pod and its ConfigMap are deleted always.
# make writes takes the Secret only while it is at most 5 minutes old.
#
#   KUBE_DIR (required)   the directory with the kubeconfig (file 'config') of the cluster; KUBE_NETWORK, KUBE_NAMESPACE=shop
#   WRITES_TTY (/dev/tty) where the three lines are read from; a terminal gets its echo turned off while they are typed
#
# Exit code: 0 the Secret is there; 1 no Secret (the login failed, Keycloak does not answer, the cluster cannot be reached); 2 wrong
# arguments.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../../.." && pwd)"
. "$here/tools.sh"
. "$here/shop-closed.sh"

[ -n "${KUBE_DIR:-}" ] || { echo "writes-token: set KUBE_DIR (the kubeconfig of the cluster)" >&2; exit 2; }
[ -f "$KUBE_DIR/config" ] || { echo "writes-token: no kubeconfig at $KUBE_DIR/config" >&2; exit 1; }
KUBE_NETWORK="${KUBE_NETWORK:-host}"
namespace="${KUBE_NAMESPACE:-shop}"
tty="${WRITES_TTY:-/dev/tty}"
[ -r "$tty" ] || { echo "writes-token: $tty cannot be read: run it in a terminal" >&2; exit 2; }
secret=perf-writes-token
pod="perf-writes-login-$(date -u +%Y%m%d%H%M%S)"
state="$(mktemp -d)"
echo_off=0

cleanup() {
  status=$?
  trap '' HUP INT TERM
  trap - EXIT
  [ "$echo_off" = 0 ] || stty echo < "$tty" 2> /dev/null || true
  kc delete pod "$pod" --ignore-not-found --wait=false > /dev/null 2>&1 < /dev/null || true
  kc delete configmap "$pod" --ignore-not-found > /dev/null 2>&1 < /dev/null || true
  [ "$status" = 0 ] || kc delete secret "$secret" --ignore-not-found > /dev/null 2>&1 < /dev/null || true
  rm -rf "$state"
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' HUP INT TERM

kc delete secret "$secret" --ignore-not-found > /dev/null < /dev/null
urls="$(kc get deployment api -o json < /dev/null | py scripts/writes_check.py public-urls)" ||
  { echo "writes-token: the public addresses of the Deployment api cannot be read" >&2; exit 1; }
keycloak_public="$(printf '%s\n' "$urls" | sed -n 1p)"
admin_url="$(printf '%s\n' "$urls" | sed -n 2p)"

{
  printf 'apiVersion: v1\nkind: ConfigMap\nmetadata:\n  name: %s\n  labels: {app.kubernetes.io/name: perf-writes}\ndata:\n  panel_token.py: |\n' "$pod"
  sed 's/^/    /' "$repo/load/panel_token.py"
} | kc apply -f - > /dev/null
kc apply -f - > /dev/null <<EOF
apiVersion: v1
kind: Pod
metadata:
  name: $pod
  labels: {app.kubernetes.io/name: perf-writes}
spec:
  restartPolicy: Never
  activeDeadlineSeconds: 900
  automountServiceAccountToken: false
  enableServiceLinks: false
  containers:
    - name: login
      image: $PYTHON_IMAGE
      # Ready once Keycloak answers from this pod (the NetworkPolicy shop-closed refuses the first connections of a new pod).
      command: [sh, -c, "until wget -T 3 -qO /dev/null http://keycloak:8080/realms/backoffice; do sleep 1; done; touch /tmp/reachable; sleep 900"]
      readinessProbe:
        exec: {command: [test, -e, /tmp/reachable]}
        periodSeconds: 2
      resources:
        requests: {cpu: 50m, memory: 64Mi}
        limits: {memory: 256Mi}
      volumeMounts:
        - {name: m, mountPath: /m, readOnly: true}
  volumes:
    - name: m
      configMap: {name: $pod}
EOF
kc wait --for=condition=Ready "pod/$pod" --timeout=180s > /dev/null < /dev/null ||
  { echo "writes-token: the login pod did not reach Keycloak in 180 s" >&2; exit 1; }

echo "writes-token: log in to the panel of $admin_url (Keycloak $keycloak_public, reached inside the cluster)."
echo "writes-token: type three lines, each ended with Enter, with no echo: the login, the password, the current one-time code."
if [ -c "$tty" ]; then
  stty -echo < "$tty"
  echo_off=1
fi
# The three lines go from the terminal to the pod and the token from the pod to the Secret: no copy of either is kept here.
{
  status=0
  head -n 3 < "$tty" | kc exec -i "$pod" -- python -I /m/panel_token.py --keycloak "$keycloak_public" --admin-url "$admin_url" \
    --via http://keycloak:8080 --credentials-stdin --refresh-only || status=$?
  echo "$status" > "$state/login"
} | kc create secret generic "$secret" --from-file=refresh=/dev/stdin > /dev/null
if [ "$echo_off" = 1 ]; then
  stty echo < "$tty"
  echo_off=0
fi
echo
[ "$(cat "$state/login" 2> /dev/null)" = 0 ] || { echo "writes-token: the login failed (the reason is above); no Secret" >&2; exit 1; }
length="$(kc get secret "$secret" -o go-template='{{len (index .data "refresh")}}' < /dev/null 2> /dev/null || echo 0)"
case "$length" in "" | 0 | *[!0-9]*) echo "writes-token: the Secret has no token; deleted" >&2; exit 1 ;; esac
echo "writes-token: the Secret $secret is ready at $(date +%H:%M:%S); make writes takes it for 5 minutes"
