#!/bin/sh
# The sessions of Postgres of the cluster at this moment and who waits for whom (infra/postgres/activity.sql; docs/stack.md,
# "PostgreSQL"): make -C infra/k8s pg-activity, at the time of the problem (a slow page, a growing queue, a timeout). It only reads
# pg_stat_activity and pg_locks, so the agent runs it on its own. The text of a query of a session typed by hand can hold values:
# the output stays in the terminal and does not go into a report as it is. psql runs as postgres in the pod postgres-0, over its socket.
# Environment: KUBECONFIG (default ~/.kube/config), KUBE_NETWORK (host), KUBE_NAMESPACE (shop).
# Exit codes: 0 done; 1 failure (the pod cannot be reached, an error of psql); 2 no kubeconfig.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../../.." && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

require_kubeconfig pg-activity
namespace="${KUBE_NAMESPACE:-shop}"
kubectl -n "$namespace" exec -i postgres-0 -c postgres -- psql -X -q -v ON_ERROR_STOP=1 -U postgres -d postgres \
  < "$repo/infra/postgres/activity.sql"
