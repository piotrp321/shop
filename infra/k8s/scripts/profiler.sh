#!/bin/sh
# The diagnostic API of the cluster (templates/api-profiler.yaml): make -C infra/k8s profiler ON=1|0 KUBE_DIR=<directory> starts its
# one replica and waits until it is ready, or stops it; make -C infra/k8s profiler-forward KUBE_DIR=<directory> [PROFILER_PORT=8098]
# forwards 127.0.0.1:<port> of this computer to it until Ctrl-C. Then, in a browser or with curl on this computer:
#   http://127.0.0.1:<port>/<path>?_profile=1        the request is profiled; its token is the header X-Debug-Token
#   http://127.0.0.1:<port>/_profiler/                 the Symfony Profiler (Doctrine, events, security, serializer, cache)
#   http://127.0.0.1:<port>/?SPX_KEY=profiler&SPX_UI_URI=/   SPX: switch it on there, then the requests of the browser are
#                                                     profiled (cookie), and their flame graphs are listed on the same page
# A request to the API of the shop needs its usual token (Authorization header); the profiles keep the headers, so they stay in
# the pod. The pod serves no traffic of the shop, but it uses the databases of the shop: a profiled write is a real write.
# ON changes the cluster (a pod with up to 1 CPU and 1 GiB); the agent runs it only after the consent of the user in the
# conversation that names the operation and the host. The profiles stay on the volume after ON=0 (the Symfony Profiler deletes
# them after 2 days); the volume grows only with profiled requests (its size is printed after ON=1).
#
# Environment: KUBE_DIR (required), KUBE_NETWORK (the Docker network of kubectl, default host; the forward runs on the default
# bridge then, so that its port can be published), KUBE_NAMESPACE (shop), PROFILER_PORT (8098), PROFILER_TIMEOUT (300 s).
# Exit codes: 0 done; 1 failure (the cluster cannot be read, the pod did not become ready, the forward ended with an error);
# 2 wrong arguments.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

action="${1:-}"
if [ -z "${KUBE_DIR:-}" ]; then
  echo "profiler: set KUBE_DIR to the directory with the kubeconfig (file 'config') of the cluster" >&2
  exit 2
fi
[ -f "$KUBE_DIR/config" ] || { echo "profiler: no kubeconfig at $KUBE_DIR/config" >&2; exit 1; }
KUBE_NETWORK="${KUBE_NETWORK:-host}"
namespace="${KUBE_NAMESPACE:-shop}"
port="${PROFILER_PORT:-8098}"
timeout="${PROFILER_TIMEOUT:-300}"
for n in "$port" "$timeout"; do
  case "$n" in "" | *[!0-9]* | 0*) echo "profiler: not a positive number: $n" >&2; exit 2 ;; esac
done

case "$action" in
  1)
    kubectl -n "$namespace" scale deployment/api-profiler --replicas=1
    if ! kubectl -n "$namespace" rollout status deployment/api-profiler --timeout="${timeout}s"; then
      echo "profiler: api-profiler is not ready after ${timeout}s; its pod:" >&2
      kubectl -n "$namespace" describe pod -l app.kubernetes.io/name=api-profiler | tail -n 20 >&2 || true
      exit 1
    fi
    echo "profiler: api-profiler is ready; the profiles take:"
    kubectl -n "$namespace" exec deployment/api-profiler -c api-profiler -- du -sh /var/profiler/symfony /var/profiler/spx
    echo "profiler: forward it with make -C infra/k8s profiler-forward, stop it with make -C infra/k8s profiler ON=0"
    ;;
  0)
    kubectl -n "$namespace" scale deployment/api-profiler --replicas=0
    echo "profiler: api-profiler stopped (the profiles stay on its volume)"
    ;;
  forward)
    network="$KUBE_NETWORK"
    [ "$network" = host ] && network=bridge
    echo "profiler: http://127.0.0.1:$port/_profiler/ and http://127.0.0.1:$port/?SPX_KEY=profiler&SPX_UI_URI=/ until Ctrl-C"
    # kubectl listens on every address of its container, which only the published port of 127.0.0.1 of this computer reaches.
    docker run --rm -i -u "$(id -u):$(id -g)" -e HOME=/tmp --network "$network" -p "127.0.0.1:$port:$port" \
      -v "$KUBE_DIR:/kube:ro" -e KUBECONFIG=/kube/config "$KUBECTL_IMAGE" \
      -n "$namespace" port-forward --address 0.0.0.0 deployment/api-profiler "$port:80"
    ;;
  *)
    echo "profiler: ON=1 (start) or ON=0 (stop), or the target profiler-forward" >&2
    exit 2
    ;;
esac
