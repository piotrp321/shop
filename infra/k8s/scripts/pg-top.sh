#!/bin/sh
# The most expensive statements of Postgres of the cluster since the last reset of pg_stat_statements
# (infra/postgres/top-statements.sql; docs/features/performance-program/plan.md, "Proces"): make -C infra/k8s pg-top KUBE_DIR=<directory>
# [PG_TOP=20] reads them; make -C infra/k8s pg-top RESET=1 KUBE_DIR=<directory> sets the statistics to zero, which is the start of a
# measured run (the statistics of the statements are lost, nothing else changes; the agent runs it only within a measurement the
# user consented to). The texts are normalized by Postgres (no values), so the output can go into a report. psql runs as postgres
# in the pod postgres-0, over its socket.
# Environment: KUBE_DIR (required), KUBE_NETWORK (host), KUBE_NAMESPACE (shop), PG_TOP (20), RESET (empty or 1).
# Exit codes: 0 done; 1 failure (no kubeconfig, the pod cannot be reached, an error of psql); 2 wrong arguments.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../../.." && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

if [ -z "${KUBE_DIR:-}" ]; then
  echo "pg-top: set KUBE_DIR to the directory with the kubeconfig (file 'config') of the cluster" >&2
  exit 2
fi
[ -f "$KUBE_DIR/config" ] || { echo "pg-top: no kubeconfig at $KUBE_DIR/config" >&2; exit 1; }
KUBE_NETWORK="${KUBE_NETWORK:-host}"
namespace="${KUBE_NAMESPACE:-shop}"
top="${PG_TOP:-20}"
case "$top" in "" | *[!0-9]* | 0*) echo "pg-top: PG_TOP is not a positive number: $top" >&2; exit 2 ;; esac
case "${RESET:-}" in
  "") kubectl -n "$namespace" exec -i postgres-0 -c postgres -- psql -X -q -v ON_ERROR_STOP=1 -v top="$top" -U postgres -d postgres \
        < "$repo/infra/postgres/top-statements.sql" ;;
  1) kubectl -n "$namespace" exec -i postgres-0 -c postgres -- psql -X -q -v ON_ERROR_STOP=1 -U postgres -d postgres \
        -c 'SELECT pg_stat_statements_reset()' >/dev/null
     echo "pg-top: pg_stat_statements reset" ;;
  *) echo "pg-top: RESET is empty or 1: ${RESET}" >&2; exit 2 ;;
esac
