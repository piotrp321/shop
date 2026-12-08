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
# conversation that names the operation and the host. The profiles hold tokens and the serialized data of the responses (personal
# data of customers too; the environment of the process, with the secrets, is taken out by ProfiledRequestWithoutEnvironment of the
# API), so they are kept 24 h on the volume of the pod (PVC api-profiler-profiles, storage.profiler), also while it is stopped:
# ON=1 and ON=0 delete those older than 24 h (a stopped pod deletes nothing, so an older profile goes at the next ON), and
# CLEAN=1 with ON=1 or ON=0 deletes them all (ON=1 CLEAN=1 also empties a volume left by a stopped pod). The API, /_profiler and
# SPX answer only the pod itself (DIAGNOSTIC_FROM; /health answers the probes), where the forward arrives.
#
# Environment: KUBE_DIR (required), PROFILER_CLEAN (1: delete every profile; make: CLEAN=1), KUBE_NETWORK (the Docker network of kubectl, default host; the forward runs on a Docker
# network of its own then, so that its port can be published to 127.0.0.1 only), KUBE_NAMESPACE (shop), PROFILER_PORT (8098), PROFILER_TIMEOUT (300 s).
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
clean="${PROFILER_CLEAN:-}"
case "$clean" in "" | 0 | 1) ;; *) echo "profiler: CLEAN is 1 or empty, got '$clean'" >&2; exit 2 ;; esac
# The profiles to delete: those past the retention of 24 h, or all of them with CLEAN=1.
older="-mmin +1440"
[ "$clean" != 1 ] || older=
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
    # shellcheck disable=SC2086 # older is empty or two words of find
    kubectl -n "$namespace" exec deployment/api-profiler -c api-profiler -- find /var/profiler/symfony /var/profiler/spx -mindepth 1 $older -delete
    echo "profiler: api-profiler is ready; the profiles take:"
    kubectl -n "$namespace" exec deployment/api-profiler -c api-profiler -- du -sh /var/profiler/symfony /var/profiler/spx
    echo "profiler: forward it with make -C infra/k8s profiler-forward, stop it with make -C infra/k8s profiler ON=0"
    ;;
  0)
    # The pods of the Deployment, if one runs: the retention (or CLEAN=1) before it stops; the rest stays on the volume.
    pods="$(kubectl -n "$namespace" get pods -l app.kubernetes.io/name=api-profiler --field-selector=status.phase=Running -o name)"
    for pod in $pods; do
      # shellcheck disable=SC2086 # older is empty or two words of find
      kubectl -n "$namespace" exec "$pod" -c api-profiler -- find /var/profiler/symfony /var/profiler/spx -mindepth 1 $older -delete
    done
    kubectl -n "$namespace" scale deployment/api-profiler --replicas=0
    if [ -z "$pods" ] && [ "$clean" = 1 ]; then
      echo "profiler: api-profiler was not running; it stays stopped and nothing was deleted (ON=1 CLEAN=1 empties its volume)"
    elif [ -z "$pods" ]; then
      echo "profiler: api-profiler was not running; it stays stopped"
    elif [ "$clean" = 1 ]; then
      echo "profiler: every profile deleted, api-profiler stopped"
    else
      echo "profiler: api-profiler stopped; the profiles of the last 24 h stay on its volume (ON=0 CLEAN=1 deletes them all)"
    fi
    ;;
  forward)
    forward_network
    echo "profiler: http://127.0.0.1:$port/_profiler/ and http://127.0.0.1:$port/?SPX_KEY=profiler&SPX_UI_URI=/ until Ctrl-C"
    # kubectl listens on every address of its container, on a network of its own: only the published port of 127.0.0.1 reaches it.
    docker run --rm -i --name "$forward_name" -u "$(id -u):$(id -g)" -e HOME=/tmp --network "$forward_network" -p "127.0.0.1:$port:$port" \
      -v "$KUBE_DIR:/kube:ro" -e KUBECONFIG=/kube/config "$KUBECTL_IMAGE" \
      -n "$namespace" port-forward --address 0.0.0.0 deployment/api-profiler "$port:80"
    ;;
  *)
    echo "profiler: ON=1 (start) or ON=0 (stop), or the target profiler-forward" >&2
    exit 2
    ;;
esac
