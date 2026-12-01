#!/bin/sh
# The CPU and heap profiles of the Node of the shop on the cluster (docs/features/performance-program/plan.md, "Proces"):
# make -C infra/k8s node-inspect APP=store|store-checkout KUBE_DIR=<directory> [INSPECT_PORT=9229] opens the inspector of Node in the
# running pod (SIGUSR1 to its process 1, node server.js: no restart, no change of the Deployment) and forwards 127.0.0.1:<port> of this
# computer to it until Ctrl-C. Then chrome://inspect (Configure: 127.0.0.1:<port>) gives the Performance (CPU profile) and the Memory
# (heap snapshot, allocation sampling) of the server. The inspector listens on 127.0.0.1 of the pod only, so only a port-forward of
# someone with access to the cluster reaches it; it stays open until the pod is made again (the next deploy). Recording slows the
# server: never during an acceptance measurement. It changes the running pod, so the agent runs it only after the consent of the user
# in the conversation that names the operation and the host.
# Environment: KUBE_DIR (required), KUBE_NETWORK (host; the forward runs on a Docker network of its own then), KUBE_NAMESPACE (shop),
# INSPECT_PORT (9229).
# Exit codes: 0 done (Ctrl-C); 1 failure (no kubeconfig, the pod cannot be reached, the forward ended with an error); 2 wrong arguments.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

app="${1:-}"
case "$app" in
  store | store-checkout) ;;
  *) echo "node-inspect: APP=store or APP=store-checkout" >&2; exit 2 ;;
esac
if [ -z "${KUBE_DIR:-}" ]; then
  echo "node-inspect: set KUBE_DIR to the directory with the kubeconfig (file 'config') of the cluster" >&2
  exit 2
fi
[ -f "$KUBE_DIR/config" ] || { echo "node-inspect: no kubeconfig at $KUBE_DIR/config" >&2; exit 1; }
KUBE_NETWORK="${KUBE_NETWORK:-host}"
namespace="${KUBE_NAMESPACE:-shop}"
port="${INSPECT_PORT:-9229}"
case "$port" in "" | *[!0-9]* | 0*) echo "node-inspect: INSPECT_PORT is not a positive number: $port" >&2; exit 2 ;; esac

# One pod, named once: the signal and the forward must reach the same pod (during a rollout the Deployment has two).
if ! pod="$(kubectl -n "$namespace" get pods -l "app.kubernetes.io/name=$app" --field-selector=status.phase=Running \
  -o jsonpath='{.items[0].metadata.name}')" || [ -z "$pod" ]; then
  echo "node-inspect: no running pod of $app" >&2
  exit 1
fi
if ! kubectl -n "$namespace" exec "pod/$pod" -c "$app" -- sh -c 'kill -USR1 1'; then
  echo "node-inspect: could not signal the Node of pod/$pod" >&2
  exit 1
fi
forward_network
echo "node-inspect: the inspector of pod/$pod on 127.0.0.1:$port (chrome://inspect, Configure) until Ctrl-C"
docker run --rm -i --name "$forward_name" -u "$(id -u):$(id -g)" -e HOME=/tmp --network "$forward_network" -p "127.0.0.1:$port:$port" \
  -v "$KUBE_DIR:/kube:ro" -e KUBECONFIG=/kube/config "$KUBECTL_IMAGE" \
  -n "$namespace" port-forward --address 0.0.0.0 "pod/$pod" "$port:9229"
