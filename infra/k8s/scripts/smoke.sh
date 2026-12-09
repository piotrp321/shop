#!/bin/sh
# The smoke test: the chart with the profile `ci` on an empty k3d cluster, with the production images built here and imported
# into the cluster (never pushed). Install the revision r1, wait until every version Job completed and every Deployment and
# StatefulSet is ready, run the basic HTTP checks of smoke/checks.py through the ingress; then upgrade to the revision r2 (the
# same images under a new tag: the version Jobs run again) and the same wait and checks. The cluster and the images are deleted
# on every exit.
#
#   SMOKE_BUILD=0      use the images shop-smoke-<cluster>/<app>:r1 that are already there (CI builds them)
#   SMOKE_KEEP=1       keep the cluster after a failure, to look at it (delete it by hand)
#   SMOKE_TIMEOUT=900  seconds to wait for the cluster to settle after the install and the upgrade
#
# The tools run in containers on the Docker network of the cluster, so no port of the host is used and several clusters (one
# per COMPOSE_PROJECT_NAME, the cluster sm-<COMPOSE_PROJECT_NAME>) can run side by side.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

SMOKE_BUILD="${SMOKE_BUILD:-1}"
SMOKE_TIMEOUT="${SMOKE_TIMEOUT:-900}"
namespace=shop

log() { printf '\n== %s (%ss)\n' "$1" "$(( $(date +%s) - started ))"; }
started="$(date +%s)"

# The name of the cluster: from COMPOSE_PROJECT_NAME (or the .env of the worktree), at most 32 characters.
project="${COMPOSE_PROJECT_NAME:-}"
if [ -z "$project" ] && [ -f "$TOOLS_REPO/.env" ]; then
  project="$(sed -n 's/^COMPOSE_PROJECT_NAME=//p' "$TOOLS_REPO/.env" | head -n 1)"
fi
project="$(printf '%s' "${project:-shop}" | tr 'A-Z_' 'a-z-' | tr -c 'a-z0-9\n-' '-')"
cluster="sm-$project"
if [ "${#cluster}" -gt 32 ]; then
  cluster="$(printf '%s' "$cluster" | cut -c1-22)-$(printf '%s' "$project" | cksum | cut -d' ' -f1 | cut -c1-8)"
fi
node="k3d-$cluster-server-0"
# The images of this run are tagged <registry>/<app>:rN with a registry of their own (the name of the cluster, which
# comes from COMPOSE_PROJECT_NAME), so that runs from several worktrees never overwrite or delete each other's images.
registry="shop-smoke-$cluster"
KUBE_NETWORK="k3d-$cluster"
mkdir -p "$TOOLS_CACHE"
work="$(mktemp -d "$TOOLS_CACHE/kube-XXXXXX")"
KUBECONFIG="$work/config"
# The images built here: the production stage of each application and Elasticsearch with its plugin.
apps="api store admin elasticsearch"

cleanup() {
  status=$?
  trap - EXIT INT TERM
  if [ "${SMOKE_KEEP:-}" = 1 ] && [ "$status" -ne 0 ]; then
    echo "smoke: SMOKE_KEEP=1, the failed cluster $cluster stays: k3d cluster delete $cluster" >&2
    exit "$status"
  fi
  echo "smoke: deleting the cluster $cluster"
  k3d cluster delete "$cluster" >/dev/null 2>&1 || echo "smoke: could not delete the cluster $cluster" >&2
  for tag in r1 r2; do
    for app in $apps; do docker rmi -f "$registry/$app:$tag" >/dev/null 2>&1 || true; done
  done
  rm -rf "$work"
  if [ "$status" -eq 0 ]; then echo "smoke: ok"; else echo "smoke: FAILED (exit $status)" >&2; fi
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

kc() { kubectl -n "$namespace" "$@"; }
# The basic HTTP checks of smoke/checks.py inside the cluster (python in the pod smoke-tools).
checks() { kc exec -i smoke-tools -- python -I - < "$here/../smoke/checks.py"; }

build_images() {
  for app in api store admin; do
    echo "smoke: docker build --target prod $app"
    docker build -q --target prod -t "$registry/$app:r1" "$TOOLS_REPO/apps/$app" >/dev/null
  done
  echo "smoke: docker build elasticsearch (infra/elasticsearch)"
  docker build -q -t "$registry/elasticsearch:r1" "$TOOLS_REPO/infra/elasticsearch" >/dev/null
}

# retag <from> <to>: the same images under another revision (a new revision of the chart, the same code).
retag() {
  for app in $apps; do docker tag "$registry/$app:$1" "$registry/$app:$2"; done
}

# import_images <revision>: the images of that revision into the node, checked there before any helm upgrade uses them
# (import-images.sh: k3d may end with 0 without importing them).
import_images() {
  # shellcheck disable=SC2046 # the names have no spaces
  sh "$here/import-images.sh" "$cluster" "$node" $(for app in $apps; do echo "$registry/$app:$1"; done)
}

dump_state() {
  echo "---- pods" >&2
  kc get pods -o wide >&2 || true
  echo "---- jobs" >&2
  kc get jobs >&2 || true
  for pod in $(kc get pods -o jsonpath='{range .items[?(@.status.phase!="Succeeded")]}{.metadata.name}{"\n"}{end}' 2>/dev/null); do
    ready="$(kc get pod "$pod" -o jsonpath='{.status.conditions[?(@.type=="Ready")].status}' 2>/dev/null || true)"
    [ "$ready" = "True" ] && continue
    echo "---- logs of $pod" >&2
    kc logs "$pod" --all-containers --tail=25 >&2 2>&1 || true
  done
  echo "---- events" >&2
  kc get events --sort-by=.lastTimestamp 2>/dev/null | tail -n 25 >&2 || true
}

# Fails at once on what cannot recover: a job out of attempts, a container that keeps crashing, an image that is not there.
check_failures() {
  failed="$(kc get jobs -l shop/job-kind=version -o jsonpath='{range .items[*]}{.metadata.name}{" "}{.status.conditions[?(@.type=="Failed")].status}{"\n"}{end}' | awk '$2 == "True" {print $1}')"
  if [ -n "$failed" ]; then
    echo "smoke: failed jobs: $failed" >&2
    dump_state
    return 1
  fi
  broken="$(kc get pods -o jsonpath='{range .items[*]}{.metadata.name}{range .status.initContainerStatuses[*]}{" "}{.state.waiting.reason}:{.restartCount}{end}{range .status.containerStatuses[*]}{" "}{.state.waiting.reason}:{.restartCount}{end}{"\n"}{end}' \
    | awk '{ for (i = 2; i <= NF; i++) { split($i, p, ":"); if ((p[1] == "CrashLoopBackOff" && p[2] >= 3) || p[1] == "ErrImageNeverPull" || p[1] == "InvalidImageName") { print $1 ": " p[1]; break } } }')"
  if [ -n "$broken" ]; then
    echo "smoke: pods that cannot start:" >&2
    echo "$broken" >&2
    dump_state
    return 1
  fi
}

# The StatefulSets whose rolling update has not ended, one line each (nothing when every one is rolled out): the controller has seen
# the last spec, every replica runs the update revision (currentRevision = updateRevision) and is ready.
# name generation observedGeneration replicas readyReplicas updatedReplicas currentRevision updateRevision
# A failed read is a line too: it must never pass for a rolled-out cluster.
statefulsets_in_rollout() {
  statefulsets="$(kc get statefulsets -o jsonpath='{range .items[*]}{.metadata.name}{" "}{.metadata.generation}{" "}{.status.observedGeneration}{" "}{.spec.replicas}{" "}{.status.readyReplicas}{" "}{.status.updatedReplicas}{" "}{.status.currentRevision}{" "}{.status.updateRevision}{"\n"}{end}')" || {
    echo "(cannot read the StatefulSets)"
    return 0
  }
  printf '%s\n' "$statefulsets" | awk 'NF && (NF != 8 || $2 != $3 || $5 != $4 || $6 != $4 || $7 != $8) {print}'
}

# Every version job complete (there must be five; a running job has no succeeded, and its line must
# count), all deployments and statefulsets rolled out with the new pods ready.
all_ready() {
  # name=succeeded per job: a job that still runs is "name=" and is not ready.
  jobs="$(kc get jobs -l shop/job-kind=version -o jsonpath='{range .items[*]}{.metadata.name}={.status.succeeded}{"\n"}{end}')"
  [ "$(echo "$jobs" | grep -c .)" -ge 5 ] || return 1
  [ -z "$(echo "$jobs" | grep . | grep -v '=1$' || true)" ] || return 1
  # name generation observedGeneration spec.replicas status.replicas updatedReplicas readyReplicas availableReplicas. Every Deployment has
  # the one replica of the chart. A Deployment with no
  # replicas has no status counters: kubectl prints empty fields, which split on single spaces stay in place and count as 0.
  not_ready="$(kc get deployments -o jsonpath='{range .items[*]}{.metadata.name}{" "}{.metadata.generation}{" "}{.status.observedGeneration}{" "}{.spec.replicas}{" "}{.status.replicas}{" "}{.status.updatedReplicas}{" "}{.status.readyReplicas}{" "}{.status.availableReplicas}{"\n"}{end}' \
    | awk -F'[ ]' '{ want = 1 } NF != 8 || $1 == "" || $2 != $3 || $4 != want || $5 + 0 != want || $6 + 0 != want || $7 + 0 != want || $8 + 0 != want {print}')"
  [ -z "$not_ready" ] || return 1
  [ -z "$(statefulsets_in_rollout)" ]
}

wait_ready() {
  deadline=$(( $(date +%s) + SMOKE_TIMEOUT ))
  while :; do
    check_failures || return 1
    if all_ready; then
      echo "smoke: all jobs complete and all deployments ready ($1)"
      return 0
    fi
    if [ "$(date +%s)" -ge "$deadline" ]; then
      echo "smoke: not settled in ${SMOKE_TIMEOUT} s ($1)" >&2
      dump_state
      return 1
    fi
    sleep 5
  done
}

# k3s installs Traefik and its CRDs (the Middleware of the chart) in the background after the node is ready.
wait_for_traefik() {
  deadline=$(( $(date +%s) + 300 ))
  until kubectl get crd middlewares.traefik.io >/dev/null 2>&1; do
    if [ "$(date +%s)" -ge "$deadline" ]; then echo "smoke: the CRDs of Traefik were not installed in 300 s" >&2; return 1; fi
    sleep 3
  done
  kubectl wait --for=condition=established crd/middlewares.traefik.io --timeout=120s >/dev/null
}

# The pod the checks run in: python with the standard library only.
create_tools_pod() {
  kc apply -f - >/dev/null <<'YAML'
apiVersion: v1
kind: Pod
metadata:
  name: smoke-tools
  # The label lets it through the NetworkPolicies elasticsearch-clients and mailpit-clients of the chart.
  labels:
    app.kubernetes.io/name: smoke-tools
spec:
  terminationGracePeriodSeconds: 0
  containers:
    - name: python
      image: python:3.13-alpine
      command: ["sleep", "infinity"]
YAML
}

# install <revision>: the chart of the repository with the local images of that revision.
install() {
  helm_cluster upgrade --install shop charts/shop --namespace "$namespace" --create-namespace \
    -f environments/ci/values.yaml --set "image.tag=$1" --set "image.registry=$registry" >/dev/null
}

log "images"
if [ "$SMOKE_BUILD" = 1 ]; then build_images; fi
for app in $apps; do
  docker image inspect "$registry/$app:r1" >/dev/null 2>&1 || { echo "smoke: image $registry/$app:r1 is missing" >&2; exit 1; }
done

log "cluster $cluster ($K3S_IMAGE)"
k3d cluster delete "$cluster" >/dev/null 2>&1 || true
k3d cluster create "$cluster" --no-lb --image "$K3S_IMAGE" --wait --timeout 300s \
  --k3s-arg '--disable=metrics-server@server:*' --k3s-arg '--disable=servicelb@server:*' >/dev/null
k3d kubeconfig get "$cluster" | sed -E "s#server: https://[^:]+:[0-9]+#server: https://$node:6443#" > "$KUBECONFIG"
import_images r1

log "install r1"
wait_for_traefik
install r1
create_tools_pod
wait_ready "install r1"
kc wait --for=condition=Ready pod/smoke-tools --timeout=180s >/dev/null
checks

log "upgrade r2: the same code, a new revision"
for app in $apps; do docker tag "$registry/$app:r1" "$registry/$app:r2"; done
import_images r2
install r2
wait_ready "upgrade r2"
checks
