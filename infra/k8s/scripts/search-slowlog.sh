#!/bin/sh
# The search slowlog of the product index (docs/features/performance-program/plan.md, "Proces"): make -C infra/k8s search-slowlog ON=1
# KUBE_DIR=<directory> [SLOWLOG_THRESHOLD=500ms] logs every query and fetch phase of a shard slower than the threshold; ON=0 sets the
# thresholds back to the default (off). The slowlog goes to the standard output of the pod elasticsearch, so to Loki with the other
# logs of the pod (Grafana Cloud, {namespace="shop", container="elasticsearch"} |= "index_search_slowlog"). It holds the query of the
# search (the phrase and the filters), never a user (include.user false). Only the settings of the index behind the alias products
# change; nothing else. It is part of a measurement on the server: the agent runs it only after the consent of the user in the
# conversation that names the operation and the host, and switches it off at the end of the window.
# Environment: KUBE_DIR (required), KUBE_NETWORK (host), KUBE_NAMESPACE (shop), SLOWLOG_THRESHOLD (500ms).
# Exit codes: 0 done; 1 failure (no kubeconfig, the pod cannot be reached, Elasticsearch answered with an error); 2 wrong arguments.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

if [ -z "${KUBE_DIR:-}" ]; then
  echo "search-slowlog: set KUBE_DIR to the directory with the kubeconfig (file 'config') of the cluster" >&2
  exit 2
fi
[ -f "$KUBE_DIR/config" ] || { echo "search-slowlog: no kubeconfig at $KUBE_DIR/config" >&2; exit 1; }
KUBE_NETWORK="${KUBE_NETWORK:-host}"
namespace="${KUBE_NAMESPACE:-shop}"
threshold="${SLOWLOG_THRESHOLD:-500ms}"
case "$threshold" in
  [1-9]*ms | [1-9]*s) case "${threshold%%[ms]*}" in *[!0-9]*) echo "search-slowlog: SLOWLOG_THRESHOLD is not <n>ms or <n>s: $threshold" >&2; exit 2 ;; esac ;;
  *) echo "search-slowlog: SLOWLOG_THRESHOLD is not <n>ms or <n>s: $threshold" >&2; exit 2 ;;
esac
case "${1:-}" in
  1) value="\"$threshold\"" ;;
  0) value=null ;;
  *) echo "search-slowlog: ON=1 (switch on) or ON=0 (switch off)" >&2; exit 2 ;;
esac
body="{\"index.search.slowlog.threshold.query.warn\":$value,\"index.search.slowlog.threshold.fetch.warn\":$value,\"index.search.slowlog.include.user\":false}"
answer="$(kubectl -n "$namespace" exec statefulset/elasticsearch -c elasticsearch -- curl -sS -X PUT -H 'Content-Type: application/json' \
  -d "$body" -w '\n%{http_code}' 'http://localhost:9200/products/_settings')" || {
  echo "search-slowlog: Elasticsearch could not be reached through the pod elasticsearch" >&2
  exit 1
}
code="${answer##*
}"
if [ "$code" != 200 ]; then
  echo "search-slowlog: Elasticsearch answered $code: ${answer%
*}" >&2
  exit 1
fi
[ "$1" = 1 ] && echo "search-slowlog: on, threshold $threshold (switch it off with ON=0)" || echo "search-slowlog: off"
