#!/bin/sh
# The rebuild of the search index on the cluster: `make -C infra/k8s reindex KUBE_DIR=<directory>` (docs/features/search/spec.md,
# "Infrastruktura"). The Job comes from the suspended CronJob reindex of the deployed chart, so catalog:reindex runs with the image, the
# environment and the secrets of the deployed revision (the new index has one primary shard, set in the code of the API). The Job runs
# `catalog:reindex --async --wait` (docs/features/async-indexing/spec.md): it starts a run, whose batches are written by the replicas of
# the Deployment worker-indexing (in parallel; the Job scales it to workers.indexing.rebuildReplicas of the values and back to
# workers.indexing.replicas when it ends or fails), and waits for its end (exit code 0 the
# alias is on the new index, 1 it is where it was, 2 its state is unknown). The shop
# stays open: the run builds a new index, checks it and only then moves the alias products, and a run that failed leaves the alias where it was. A change
# of a product, a price or a stock level written while the index is built reaches the new index too, through the alias products-rebuild
# (docs/features/search/spec.md, "Zapisy w trakcie przebudowy"). A deployment during a rebuild with workers.indexing.rebuildReplicas
# equal to maxReplicas is not supported: the node budget does not hold the Jobs and the extra pods of a version next to the most replicas
# of worker-indexing (tests/budget.py), so wait for the end of the rebuild. A deployment that changes the index definition or the
# documents needs a new rebuild after it.
# Steps:
#   1. checks without changes: the CronJob reindex is there and scales worker-indexing; the Deployment worker-indexing has a ready replica (without one the
#      batches would wait in the queue until the Job gives up for lack of progress); no Job of the namespace is active, except one of the CronJobs
#      rate-limit-check, queue-check, order-expiry and sitemap-generate (short checks that do not touch the index; active_jobs
#      of scripts/shop-closed.sh); the index of the alias products can
#      be read from Elasticsearch;
#   2. says which index the alias is on (its shards, which may be several in an index built before the model with one), that the new
#      one gets one shard, and goes on only after `tak`;
#   3. reads the Jobs again: one that started while the script waited for the answer is a refusal; then the Job reindex-<UTC time> from the CronJob, waited for until it completes or fails (at most its
#      activeDeadlineSeconds; a run that is already active, in this Job or another process, refuses it with exit code 1);
#   4. the end of the log of the Job; after a Job that completed the index of the alias is read again: a new index with one
#      primary shard is the success, anything else a failure;
#   5. after a Job that completed or failed: worker-indexing is back at workers.indexing.replicas (the preStop of the sidecar
#      indexing-scale-back scales it when the pod of the Job ends, so the script waits up to 90 s); otherwise a failure that names
#      make indexing-scale.
#
# Usage: reindex.sh (make -C infra/k8s reindex), the answer on the standard input.
# Environment: KUBE_DIR (required: the directory with the kubeconfig `config` of the cluster; no default, so that no index is rebuilt
# in whatever cluster ~/.kube points at), KUBE_NETWORK (the Docker network kubectl runs on, default host), KUBE_NAMESPACE (default
# shop), JOB_POLL_SECONDS (the time between two readings of the Job, 5).
# Exit codes: 0 rebuilt; 1 refused, not confirmed or failed; 2 no KUBE_DIR.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"
# shellcheck source=kube-jobs.sh
. "$here/kube-jobs.sh"
# shellcheck source=shop-closed.sh
. "$here/shop-closed.sh"

if [ -z "${KUBE_DIR:-}" ]; then
  echo "reindex: set KUBE_DIR to the directory with the kubeconfig (file 'config') of the cluster" >&2
  exit 2
fi
KUBE_NETWORK="${KUBE_NETWORK:-host}"
namespace="${KUBE_NAMESPACE:-shop}"
if [ ! -f "$KUBE_DIR/config" ]; then
  echo "reindex: no kubeconfig at $KUBE_DIR/config (set KUBE_DIR)" >&2
  exit 1
fi

# The answer is read from the standard input of the script; every other command reads nothing (docker run -i would take it).
exec 3<&0 < /dev/null

cronjob=reindex
alias_name=products
job=""

refuse() {
  printf '%s\n' "reindex: $*" >&2
  echo "reindex: nothing changed" >&2
  exit 1
}

# py_json <python expression of d, the JSON document on the standard input>: prints the value (a string).
py_json() {
  py -c "import json, sys
d = json.load(sys.stdin)
print($1)"
}

# alias_index: "<index> <primary shards> <Lucene documents>" of the one index the alias is on (the documents of Lucene count the nested
# documents of the variants too, so they are more than the products of the log of the Job); fails when Elasticsearch cannot be asked or the
# alias is not on exactly one index.
alias_index() {
  kubectl -n "$namespace" exec statefulset/elasticsearch -- curl -fsS \
    "http://localhost:9200/_cat/indices/$alias_name?format=json&h=index,pri,docs.count" |
    py_json '"%s %d %d" % (d[0]["index"], int(d[0]["pri"]), int(d[0]["docs.count"])) if len(d) == 1 else sys.exit(1)'
}

# scaled_back: worker-indexing is back at the replicas of the preStop of indexing-scale-back. The preStop runs when the pod of the Job ends,
# a moment after the Job does (within its grace period of 60 s), so the replicas are read up to 18 times; otherwise a failure line.
scaled_back() {
  tries=0
  while :; do
    replicas="$(kubectl -n "$namespace" get deployment worker-indexing -o 'jsonpath={.spec.replicas}')" || replicas=""
    [ "$replicas" != "$back_replicas" ] || return 0
    tries=$((tries + 1))
    [ "$tries" -lt 18 ] || break
    sleep "${JOB_POLL_SECONDS:-5}"
  done
  echo "reindex: FAILED: worker-indexing has ${replicas:-an unknown number of} replica(s), not the $back_replicas of workers.indexing.replicas (the Job did not scale it back): make -C infra/k8s indexing-scale HOST=<user>@<address> REPLICAS=$back_replicas" >&2
  return 1
}

# A signal after the Job was created: the Job goes on in the cluster, which the message says.
on_signal() {
  [ -z "$job" ] || echo "reindex: interrupted; the Job $job goes on in the cluster (kubectl -n $namespace get job $job)" >&2
  exit 130
}
trap on_signal HUP INT TERM

# ---------------------------------------------------------------------------------------------------------------
# 1. Checks, without changes
# ---------------------------------------------------------------------------------------------------------------
# The Job scales worker-indexing to workers.indexing.rebuildReplicas (the argument of its init container indexing-scale-up) and back
# when it ends (charts/shop/templates/reindex.yaml).
# Both numbers in one reading: "--replicas=<up> --replicas=<back>".
scale_args="$(kubectl -n "$namespace" get cronjob "$cronjob" -o 'jsonpath={.spec.jobTemplate.spec.template.spec.initContainers[?(@.name=="indexing-scale-up")].args[2]} {.spec.jobTemplate.spec.template.spec.initContainers[?(@.name=="indexing-scale-back")].lifecycle.preStop.exec.command[2]}')" ||
  refuse "cannot read the CronJob $cronjob of the namespace $namespace (is the cluster reachable?)"
# shellcheck disable=SC2086 # two words
set -- $scale_args
rebuild_replicas="${1:-}" back_replicas="${2:-}"
rebuild_replicas="${rebuild_replicas#--replicas=}" back_replicas="${back_replicas#--replicas=}"
case "$rebuild_replicas $back_replicas" in
  ' ' | ' '* | *' ' | *[!0-9' ']*) refuse "the CronJob $cronjob does not scale worker-indexing (no init container indexing-scale-up and indexing-scale-back): deploy the chart first" ;;
esac
# The primary shards of every index (ProductIndexDefinition::SHARDS): the facets of the search model are exact only on one shard.
shards=1

# The batches of the run are written by worker-indexing: with no ready replica they would wait in the queue.
indexing_ready="$(kubectl -n "$namespace" get deployment worker-indexing -o 'jsonpath={.status.readyReplicas}')" ||
  refuse "cannot read the Deployment worker-indexing of the namespace $namespace"
case "$indexing_ready" in
  '' | 0 | *[!0-9]*) refuse "the Deployment worker-indexing has no ready replica: the batches of the rebuild would wait in the queue (wait for its rollout or scale it up)" ;;
esac

active="$(active_jobs)" || refuse "cannot read the Jobs of the namespace $namespace"
[ -z "$active" ] || refuse "Jobs are active in the namespace $namespace: $active (wait for them to finish)"

before="$(alias_index)" || refuse "cannot read the index of the alias $alias_name from Elasticsearch (the alias has to be on exactly one index)"
# shellcheck disable=SC2086 # three words: the index, its shards, its documents
set -- $before
before_index="$1" before_shards="$2" before_documents="$3"

# ---------------------------------------------------------------------------------------------------------------
# 2. What it will do, and the confirmation
# ---------------------------------------------------------------------------------------------------------------
cat <<EOF
reindex: in the namespace $namespace of the cluster of $KUBE_DIR/config:
  - the alias $alias_name is on the index $before_index: $before_shards primary shard(s), $before_documents Lucene documents (the
    nested documents of the variants count too, so more than the products);
  - a Job of the CronJob $cronjob runs catalog:reindex --async --wait of the deployed revision: a new index with $shards primary shard(s)
    is built from the database by $rebuild_replicas replica(s) of worker-indexing in parallel (the Job scales the Deployment from
    $indexing_ready ready replica(s) to $rebuild_replicas at its start and back to $back_replicas when it ends or fails),
    checked, and only then the alias moves to it and the index $before_index is deleted;
  - the shop stays open and is served by the index $before_index until then; a run that fails leaves the alias on it.
  - a change of a product, a price or a stock level written during the build reaches the new index too (the alias
    $alias_name-rebuild); the admin panel cannot create products until the build ends (409 search-rebuild-running);
  - do not deploy until it ends: a deployment next to $rebuild_replicas replica(s) of worker-indexing may not fit the node; one
    that changes the index definition or the documents needs a new rebuild after it.
EOF
printf 'reindex: type tak to go on: '
answer=""
read -r answer <&3 || answer=""
echo
[ "$answer" = tak ] || refuse "not confirmed (no 'tak')"

# ---------------------------------------------------------------------------------------------------------------
# 3. The Jobs once more, the Job
# ---------------------------------------------------------------------------------------------------------------
# The answer may have taken long: a Job that started since the checks (a deployment, a CronJob) is a refusal before anything is created.
active="$(active_jobs)" || refuse "cannot read the Jobs of the namespace $namespace"
[ -z "$active" ] || refuse "Jobs are active in the namespace $namespace: $active (they started after the checks; wait for them to finish)"

job="reindex-$(date -u +%Y%m%d%H%M%S)"
echo "reindex: the Job $job"
cronjob_job "$cronjob" "$job" || {
  echo "reindex: FAILED: the Job $job could not be created from the CronJob $cronjob; the alias $alias_name stays on $before_index" >&2
  exit 1
}
status=0
wait_job "$job" || status=1

# ---------------------------------------------------------------------------------------------------------------
# 4. The log and the index the alias is on now
# ---------------------------------------------------------------------------------------------------------------
job_logs "$job" indexing-scale-up reindex
if [ "$status" -ne 0 ]; then
  echo "reindex: FAILED: the Job $job did not complete (its log is above; exit code 1: the alias is where it was, 2: its state was unknown); catalog:reindex moves the alias only to an index it built and checked" >&2
  after="$(alias_index)" && echo "reindex: the alias $alias_name is on (index, primary shards, Lucene documents): $after" >&2
  scaled_back || :
  exit 1
fi

after="$(alias_index)" || {
  echo "reindex: FAILED: the Job $job completed, but the index of the alias $alias_name could not be read from Elasticsearch" >&2
  exit 1
}
# shellcheck disable=SC2086 # three words: the index, its shards, its documents
set -- $after
after_index="$1" after_shards="$2" after_documents="$3"
if [ "$after_index" = "$before_index" ]; then
  echo "reindex: FAILED: the Job $job completed, but the alias $alias_name is still on the index $before_index" >&2
  exit 1
fi
if [ "$after_shards" != "$shards" ]; then
  echo "reindex: FAILED: the new index $after_index has $after_shards primary shard(s), not the $shards of the index definition" >&2
  exit 1
fi
scaled_back || {
  echo "reindex: the index itself was rebuilt: the alias $alias_name is on the index $after_index" >&2
  exit 1
}
echo "reindex: done: the alias $alias_name is on the index $after_index: $after_shards primary shard(s), $after_documents Lucene documents (before: $before_index, $before_shards primary shard(s), $before_documents Lucene documents)"
