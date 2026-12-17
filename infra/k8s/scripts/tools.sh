#!/bin/sh
# Sourced by the scripts of infra/k8s: runs every tool in a container with a pinned image, so nothing is installed on
# the host (only Docker and sh are needed, on macOS and on Linux alike). The repository is mounted read-only at /repo.
#
#   helm, kubeconform, shellcheck, actionlint, yq, py, kubeseal: tools working on files of the repository (cwd = /repo/infra/k8s)
#   k3d, kubectl: tools talking to Docker (k3d) and to a k3d cluster over its Docker network (kubectl)
#   promtool: the rules of the alerts (check rules, test rules) in the image of Prometheus, files under /cache
#   ALLOY_IMAGE: Grafana Alloy, for the test of the log masking (scripts/masking.sh), run there with docker run

TOOLS_REPO="${REPO_ROOT:-$(cd "$(dirname "$0")/../../.." && pwd)}"

HELM_IMAGE="${HELM_IMAGE:-alpine/helm:3.22.1}"
KUBECONFORM_IMAGE="${KUBECONFORM_IMAGE:-ghcr.io/yannh/kubeconform:v0.7.0}"
SHELLCHECK_IMAGE="${SHELLCHECK_IMAGE:-koalaman/shellcheck:v0.11.0}"
# Also runs shellcheck on the scripts of the steps (run:) of the workflows; the image has it.
ACTIONLINT_IMAGE="${ACTIONLINT_IMAGE:-rhysd/actionlint:1.7.12}"
YQ_IMAGE="${YQ_IMAGE:-mikefarah/yq:4.47.1}"
PYTHON_IMAGE="${PYTHON_IMAGE:-python:3.13-alpine}"
K3D_IMAGE="${K3D_IMAGE:-ghcr.io/k3d-io/k3d:5.9.0}"
# The cluster runs k3s of this version; the manifests are validated against the same Kubernetes version.
K3S_VERSION="${K3S_VERSION:-v1.36.6-k3s1}"
K3S_IMAGE="${K3S_IMAGE:-rancher/k3s:$K3S_VERSION}"
KUBERNETES_VERSION="${KUBERNETES_VERSION:-${K3S_VERSION%%-*}}"
KUBERNETES_VERSION="${KUBERNETES_VERSION#v}"
KUBECTL_IMAGE="${KUBECTL_IMAGE:-registry.k8s.io/kubectl:v$KUBERNETES_VERSION}"
# kubeseal, the client of Sealed Secrets, of the version of the controller chart pinned in argocd/apps/sealed-secrets.yaml.
KUBESEAL_IMAGE="${KUBESEAL_IMAGE:-ghcr.io/bitnami/sealed-secrets-kubeseal:0.41.2@sha256:6697225a70537d94061b56e6a138ba9ca26307a702f827dac0a77b0a007bc84f}"
# Ubuntu 26.04, the system bootstrap.sh supports: the image the test of the bootstrap runs it in (infra/k8s/tests/bootstrap).
UBUNTU_IMAGE="${UBUNTU_IMAGE:-ubuntu:26.04@sha256:6a06111c3b0a8600feadb270aec771dc239bf407b25625f93f44ab00e11f4d3c}"
# Grafana Alloy of the version that the chart k8s-monitoring pinned in argocd/apps/monitoring.yaml installs (the tag it pins in
# templates/collectors/_collector_version.tpl, "collector.alloy.pinnedImageTag"); the test of the log masking runs the stages of
# that application in it. A new chart version with another Alloy needs a new tag and digest here
# (docker buildx imagetools inspect grafana/alloy:<tag>); tests/test_log_masking.py compares the tag with the chart.
ALLOY_IMAGE="${ALLOY_IMAGE:-grafana/alloy:v1.21.3@sha256:8ab871206bd2d8f89277f53abffee5f452a293980788d52f85fa183a87a505a4}"
# Prometheus, for its promtool only (the test of the alert rules, step alerts of scripts/check.sh). A new version needs a new tag and
# digest here (docker buildx imagetools inspect prom/prometheus:<tag>).
PROMETHEUS_IMAGE="${PROMETHEUS_IMAGE:-prom/prometheus:v3.16.0@sha256:e04987641b57704f408e31f6373ba4138ecf27cb4a165d24aabb6c38fddd0f06}"
# Trivy, the scanner of the images (scripts/scan-images.sh). A new version needs a new tag and digest here
# (docker buildx imagetools inspect aquasec/trivy:<tag> --format '{{.Manifest.Digest}}').
TRIVY_IMAGE="${TRIVY_IMAGE:-aquasec/trivy:0.77.0@sha256:6c905f47039ccead7e05e9c452b9a880e02d5a410d7eb6b70fa71fd9f7f54a36}"
CURL_IMAGE="${CURL_IMAGE:-curlimages/curl:8.18.0}"

# Renders and files of the checks (the cache of the images of promtool and Alloy tests); survives between runs.
TOOLS_CACHE="${TOOLS_CACHE:-${TMPDIR:-/tmp}/shop-k8s-cache}"

tools_run() {
  mkdir -p "$TOOLS_CACHE"
  docker run --rm -i -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$TOOLS_REPO:/repo:ro" -v "$TOOLS_CACHE:/cache" \
    -w /repo/infra/k8s "$@"
}

# Runs a command and drops the notes of helm about the symlinks it follows (the files of the repository in
# charts/shop/files) from its stderr: they are not errors.
without_symlink_notes() {
  notes_file="$(mktemp)"
  notes_status=0
  "$@" 2> "$notes_file" || notes_status=$?
  grep -v 'found symbolic link' "$notes_file" >&2 || true
  rm -f "$notes_file"
  return "$notes_status"
}

helm() {
  without_symlink_notes tools_run -e HELM_CACHE_HOME=/tmp -e HELM_CONFIG_HOME=/tmp -e HELM_DATA_HOME=/tmp "$HELM_IMAGE" "$@"
}
# helm against a cluster: on its Docker network, with its kubeconfig (KUBE_NETWORK and KUBECONFIG, see kubectl below).
helm_cluster() {
  without_symlink_notes tools_run --network "$KUBE_NETWORK" -v "$KUBECONFIG:/kube/config:ro" -e KUBECONFIG=/kube/config \
    -e HELM_CACHE_HOME=/tmp -e HELM_CONFIG_HOME=/tmp -e HELM_DATA_HOME=/tmp "$HELM_IMAGE" "$@"
}
# No network: the schemas are the files of infra/k8s/schemas (scripts/fetch-schemas.sh).
kubeconform() { tools_run --network none "$KUBECONFORM_IMAGE" "$@"; }
shellcheck() { tools_run "$SHELLCHECK_IMAGE" "$@"; }
# actionlint works in the root of the repository (the workflows are in .github/workflows).
actionlint() { tools_run -w /repo "$ACTIONLINT_IMAGE" "$@"; }
yq() { tools_run "$YQ_IMAGE" "$@"; }
# kubeseal reads the secret on its standard input; the certificate is a file of the repository (mounted at /repo).
kubeseal() { tools_run "$KUBESEAL_IMAGE" "$@"; }
# promtool reads the rules and the scenarios from the cache directory (/cache); the image has it as /bin/promtool.
promtool() { tools_run --entrypoint promtool "$PROMETHEUS_IMAGE" "$@"; }
# Python without third-party packages; -I ignores the environment and the current directory.
py() { tools_run "$PYTHON_IMAGE" python -I "$@"; }

# k3d talks to the Docker daemon through its socket.
k3d() { docker run --rm -v /var/run/docker.sock:/var/run/docker.sock "$K3D_IMAGE" "$@"; }
# kubectl in a container with the standard kubeconfig: KUBECONFIG (one file, default ~/.kube/config) mounted read-only, on the
# Docker network KUBE_NETWORK (default host; smoke.sh and load.sh set both for their k3d cluster).
KUBECONFIG="${KUBECONFIG:-$HOME/.kube/config}"
KUBE_NETWORK="${KUBE_NETWORK:-host}"
kubectl() {
  docker run --rm -i -u "$(id -u):$(id -g)" -e HOME=/tmp --network "$KUBE_NETWORK" -v "$KUBECONFIG:/kube/config:ro" \
    -e KUBECONFIG=/kube/config "$KUBECTL_IMAGE" "$@"
}
# Ends the script (exit 2) when the kubeconfig is not one existing file with an absolute path (it is mounted into the container
# of kubectl, so a list of files or a relative path cannot be used): require_kubeconfig <name of the script>.
require_kubeconfig() {
  case "$KUBECONFIG" in
    /*:* | *:/*) echo "$1: KUBECONFIG names several files ($KUBECONFIG); set it to one" >&2; exit 2 ;;
    /*) ;;
    *) echo "$1: KUBECONFIG must be an absolute path, got $KUBECONFIG" >&2; exit 2 ;;
  esac
  [ -f "$KUBECONFIG" ] || { echo "$1: no kubeconfig at $KUBECONFIG (set KUBECONFIG)" >&2; exit 2; }
}

# forward_network: the Docker network of a port-forward (sets $forward_network). With KUBE_NETWORK host a network of its own, made here
# and removed on exit with the container $forward_name: the default bridge would let every container on it reach the forwarded port
# (kubectl listens on all addresses of its container), a published port of 127.0.0.1 limits only this computer. Another KUBE_NETWORK
# (k3d) is used as it is.
forward_name="shop-forward-$$"
forward_network() {
  if [ "$KUBE_NETWORK" != host ]; then
    forward_network="$KUBE_NETWORK"
    return
  fi
  forward_network="$forward_name"
  docker network create "$forward_network" > /dev/null
  trap 'docker rm -f "$forward_name" > /dev/null 2>&1 || true; docker network rm "$forward_network" > /dev/null 2>&1 || true' EXIT
  trap 'exit 130' HUP INT TERM
}

# For smoke.sh and load.sh. What cannot recover in namespace $2: a version job out of attempts, a container that keeps
# crashing, an image that is not there. Prints it after "$1: " on stderr and fails; nothing printed is success.
cluster_failures() {
  failed="$(kubectl -n "$2" get jobs -l shop/job-kind=version -o jsonpath='{range .items[*]}{.metadata.name}{" "}{.status.conditions[?(@.type=="Failed")].status}{"\n"}{end}' | awk '$2 == "True" {print $1}')"
  if [ -n "$failed" ]; then
    echo "$1: failed jobs: $failed" >&2
    return 1
  fi
  broken="$(kubectl -n "$2" get pods -o jsonpath='{range .items[*]}{.metadata.name}{range .status.initContainerStatuses[*]}{" "}{.state.waiting.reason}:{.restartCount}{end}{range .status.containerStatuses[*]}{" "}{.state.waiting.reason}:{.restartCount}{end}{"\n"}{end}' \
    | awk '{ for (i = 2; i <= NF; i++) { split($i, p, ":"); if ((p[1] == "CrashLoopBackOff" && p[2] >= 3) || p[1] == "ErrImageNeverPull" || p[1] == "InvalidImageName") { print $1 ": " p[1]; break } } }')"
  if [ -n "$broken" ]; then
    echo "$1: pods that cannot start:" >&2
    echo "$broken" >&2
    return 1
  fi
}

# For smoke.sh and load.sh: k3s installs Traefik and its CRDs (the Middleware of the chart) in the background after the
# node is ready. Waits for them at most $2 seconds (default 300); a timeout is a message after "$1: " and a failure.
# The condition Established is read in the loop: `kubectl wait --for=condition` fails at once on a CRD created a moment ago
# that has no status.conditions yet (#1199).
wait_for_traefik() {
  deadline=$(( $(date +%s) + ${2:-300} ))
  until [ "$(kubectl get crd middlewares.traefik.io -o jsonpath='{.status.conditions[?(@.type=="Established")].status}' 2>/dev/null)" = True ]; do
    if [ "$(date +%s)" -ge "$deadline" ]; then echo "$1: the CRDs of Traefik were not established in ${2:-300} s" >&2; return 1; fi
    # In the background, so that a signal of the caller is handled at once.
    sleep 3 &
    wait $! || true
  done
}
