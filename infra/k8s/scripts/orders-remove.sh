#!/bin/sh
# Removes test orders: make -C infra/k8s orders-remove NUMBERS="R-1 R-2" KUBE_DIR=<directory>. Only a cancelled, never paid guest
# order with an address of example.com, example.org or example.net and without a discount code (what a test or a profiling
# script leaves behind); infra/postgres/remove-test-orders.sql says what goes and what stays (the stock and its movements).
# First runs the removal in a transaction that is rolled back and prints the orders and the counts; then goes on only after
# the word `tak` on the standard input and runs it again with a commit. It cannot be undone. psql runs as postgres in the pod
# postgres-0 on the database shop. The agent runs it only after the consent of the user in the conversation.
# Environment: KUBE_DIR (required), KUBE_NETWORK (host), KUBE_NAMESPACE (shop), NUMBERS.
# Exit codes: 0 removed; 1 refused, not confirmed or a failure (nothing changed); 2 wrong arguments.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../../.." && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

if [ -z "${KUBE_DIR:-}" ]; then
  echo "orders-remove: set KUBE_DIR to the directory with the kubeconfig (file 'config') of the cluster" >&2
  exit 2
fi
[ -f "$KUBE_DIR/config" ] || { echo "orders-remove: no kubeconfig at $KUBE_DIR/config" >&2; exit 1; }
KUBE_NETWORK="${KUBE_NETWORK:-host}"
namespace="${KUBE_NAMESPACE:-shop}"
numbers="$(printf '%s' "${NUMBERS:-}" | tr -s ' ' '\n' | sed '/^$/d' | sort -u | tr '\n' ' ' | sed 's/ $//')"
[ -n "$numbers" ] || { echo "orders-remove: set NUMBERS=\"R-<number> ...\"" >&2; exit 2; }
for number in $numbers; do
  case "$number" in R-[0-9]*) ;; *) echo "orders-remove: not an order number: $number" >&2; exit 2 ;; esac
  case "${number#R-}" in *[!0-9]*) echo "orders-remove: not an order number: $number" >&2; exit 2 ;; esac
done

run() {
  kubectl -n "$namespace" exec -i postgres-0 -c postgres -- psql -X -v ON_ERROR_STOP=1 -v numbers="$numbers" -v apply="$1" \
    -U postgres -d shop < "$repo/infra/postgres/remove-test-orders.sql"
}

run off || { echo "orders-remove: refused or failed, nothing changed" >&2; exit 1; }
cat << EOF2
orders-remove: in the namespace $namespace, the database shop:
  - REMOVES the orders $numbers (shown above) with their lines, history, payments and released reservations; it cannot be undone.
  The stock and its movements stay as they are.
EOF2
printf 'orders-remove: type tak to go on: '
answer=""
read -r answer || true
echo
if [ "$answer" != tak ]; then
  echo "orders-remove: not confirmed (no 'tak'), nothing changed" >&2
  exit 1
fi
run on || { echo "orders-remove: the removal failed and was rolled back, nothing changed" >&2; exit 1; }
echo "orders-remove: removed $numbers"
