#!/bin/sh
# Sets the number of replicas of worker-indexing on the cluster, over SSH: `make -C infra/k8s indexing-scale HOST=<user>@<address>
# REPLICAS=<n>` (docs/features/async-indexing/spec.md, "Integracje i pomiar"). The replicas consume the batches of a full rebuild of
# the search index in parallel, so the number can change while a rebuild runs: a new replica takes the next batch from the queue, a
# replica that stops finishes the message it handles (SIGTERM ends messenger:consume after it), and a batch cut off by a kill goes back
# to the queue and is counted once (the batch row of the run). Argo CD leaves the replicas of this one Deployment to the cluster
# (ignoreDifferences in argocd/apps/shop.yaml) and applies workers.indexing.replicas of the values only when it creates it.
# It changes a setting of the server, so the agent runs it only after the consent of the user in the conversation that names the
# operation and the host (no `tak`: the number can be set back the same way).
# Steps, each a failure with a message and exit code 1 when it does not hold:
#   1. reads the annotation shop/max-replicas of the Deployment (workers.indexing.maxReplicas: the most replicas the budget of the
#      node fits, tests/test_workloads.py) and its replicas; REPLICAS above the annotation is refused without changes;
#   2. kubectl scale, then kubectl rollout status (at most INDEXING_SCALE_TIMEOUT seconds, 300): every replica is ready;
#   3. reads the annotation and the replicas again: a deploy during the rollout can have lowered workers.indexing.maxReplicas (Argo CD
#      neither heals nor scales the replicas, so they would stay above it); replicas above the annotation now are an error that says
#      what to do, and the script sets nothing back.
#
# Usage: indexing-scale.sh <user@address> <replicas>      Environment: SSH_OPTS, INDEXING_SCALE_TIMEOUT
# Exit codes: 0 set and ready; 1 the server or the Deployment cannot be read, no or a wrong annotation, REPLICAS above it (nothing
# changed), the scale failed or the replicas did not become ready in time, or after the rollout the replicas are above the annotation
# (or it cannot be read again: the result is unverified); 2 wrong arguments (no HOST, a HOST that is not
# <user>@<address>, no REPLICAS, REPLICAS that is not a positive integer).
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=remote.sh
. "$here/remote.sh"

check_host indexing-scale "${1:-}"
replicas="${2:-}"
[ -n "$replicas" ] || { echo "indexing-scale: set REPLICAS=<number of replicas of worker-indexing>" >&2; exit 2; }
check_number indexing-scale REPLICAS "$replicas" 99
timeout="${INDEXING_SCALE_TIMEOUT:-300}"
check_number indexing-scale INDEXING_SCALE_TIMEOUT "$timeout" 3600
deployment=worker-indexing

# kube <arguments...>: kubectl of the server in the namespace shop; the standard input of ssh is closed.
kube() {
  remote_root k3s kubectl -n shop "$@" < /dev/null
}

read_out="$(kube get deployment "$deployment" -o "'jsonpath={.spec.replicas} {.metadata.annotations.shop/max-replicas}'")" || {
  echo "indexing-scale: could not read the Deployment $deployment on $host (the server or kubectl failed); nothing was changed" >&2
  exit 1
}
# Two words: the replicas, then the annotation (missing when the answer has no space).
current="${read_out%% *}"
case "$read_out" in
  *" "*) max="${read_out#* }" ;;
  *) max="" ;;
esac
case "$max" in
  "" | *[!0-9]*) echo "indexing-scale: the Deployment $deployment on $host has no annotation shop/max-replicas with a number ('$max'): deploy a revision with it; nothing was changed" >&2; exit 1 ;;
esac
if [ "$replicas" -gt "$max" ]; then
  echo "indexing-scale: REPLICAS $replicas is above $max, the most replicas of $deployment the budget of the node fits (workers.indexing.maxReplicas); nothing was changed" >&2
  exit 1
fi

kube scale deployment "$deployment" "--replicas=$replicas" > /dev/null || {
  echo "indexing-scale: kubectl scale of $deployment to $replicas failed on $host; it has $current replica(s) as far as known" >&2
  exit 1
}
kube rollout status deployment "$deployment" "--timeout=${timeout}s" > /dev/null || {
  echo "indexing-scale: $deployment was scaled to $replicas, but not every replica became ready in ${timeout} s (kubectl -n shop get pods -l app.kubernetes.io/name=$deployment)" >&2
  exit 1
}
# The state after the rollout, read again: a deploy in the meantime may have changed the maximum.
read_out="$(kube get deployment "$deployment" -o "'jsonpath={.spec.replicas} {.metadata.annotations.shop/max-replicas}'")" || {
  echo "indexing-scale: $deployment was scaled to $replicas and is ready, but could not verify the replicas against shop/max-replicas on $host (the server or kubectl failed)" >&2
  exit 1
}
now="${read_out%% *}"
case "$read_out" in
  *" "*) after_max="${read_out#* }" ;;
  *) after_max="" ;;
esac
case "$now:$after_max" in
  "" | *[!0-9:]* | :* | *:) echo "indexing-scale: $deployment was scaled to $replicas and is ready, but could not verify the replicas against shop/max-replicas on $host (read '$read_out': no number or no annotation)" >&2; exit 1 ;;
esac
if [ "$now" -gt "$after_max" ]; then
  echo "indexing-scale: $deployment on $host has $now replica(s), above $after_max, the maximum now (workers.indexing.maxReplicas was $max when this run started: a deploy changed it, or the replicas were set again); nothing was set back, set them: make -C infra/k8s indexing-scale HOST=$host REPLICAS=$after_max (or fewer)" >&2
  exit 1
fi
echo "indexing-scale: $deployment on $host: $current -> $replicas replica(s), all ready (at most $after_max)"
