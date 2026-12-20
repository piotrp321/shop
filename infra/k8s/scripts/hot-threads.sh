#!/bin/sh
# What the threads of Elasticsearch of the cluster do at this moment (_nodes/hot_threads; docs/stack.md, "Elasticsearch"): make -C
# infra/k8s hot-threads [HOT_THREADS=3] [HOT_THREADS_INTERVAL=500ms] [HOT_THREADS_TYPE=cpu|wait|block], at the time of the problem
# (a slow search, CPU of the node at its limit). Elasticsearch samples the threads for the interval and prints the busiest ones
# with their stacks (search, write, merge, refresh, GC); the idle ones are left out. It changes nothing, so the agent runs it on its
# own. The stacks hold names of indexes and classes, never a query or a user.
# Environment: KUBECONFIG (default ~/.kube/config), KUBE_NETWORK (host), KUBE_NAMESPACE (shop), HOT_THREADS (3),
# HOT_THREADS_INTERVAL (500ms), HOT_THREADS_TYPE (cpu).
# Exit codes: 0 done; 1 failure (no kubeconfig, the pod cannot be reached, Elasticsearch answered with an error); 2 wrong arguments.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

threads="${HOT_THREADS:-3}"
interval="${HOT_THREADS_INTERVAL:-500ms}"
type="${HOT_THREADS_TYPE:-cpu}"
case "$threads" in "" | *[!0-9]* | 0*) echo "hot-threads: HOT_THREADS is not a positive number: $threads" >&2; exit 2 ;; esac
case "$interval" in
  [1-9]*ms | [1-9]*s) case "${interval%%[ms]*}" in *[!0-9]*) echo "hot-threads: HOT_THREADS_INTERVAL is not <n>ms or <n>s: $interval" >&2; exit 2 ;; esac ;;
  *) echo "hot-threads: HOT_THREADS_INTERVAL is not <n>ms or <n>s: $interval" >&2; exit 2 ;;
esac
case "$type" in cpu | wait | block) ;; *) echo "hot-threads: HOT_THREADS_TYPE is cpu, wait or block, got '$type'" >&2; exit 2 ;; esac
require_kubeconfig hot-threads
namespace="${KUBE_NAMESPACE:-shop}"
path="_nodes/hot_threads?threads=$threads&interval=$interval&type=$type&ignore_idle_threads=true"
answer="$(kubectl -n "$namespace" exec statefulset/elasticsearch -c elasticsearch -- sh -c \
  "curl -sS -u \"shop:\$ELASTICSEARCH_PASSWORD\" -w '\\n%{http_code}' \"http://localhost:9200/\$1\"" sh "$path" < /dev/null)" || {
  echo "hot-threads: Elasticsearch could not be reached through the pod elasticsearch" >&2
  exit 1
}
code="${answer##*
}"
if [ "$code" != 200 ]; then
  echo "hot-threads: Elasticsearch answered $code: ${answer%
*}" >&2
  exit 1
fi
printf '%s\n' "${answer%
*}"
