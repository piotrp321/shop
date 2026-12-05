#!/bin/sh
# Loads the demo data again, wiping what is there: `make -C infra/k8s reinitialize HOST=<user>@<address>`. For an
# interrupted initialization (the job initialize ends with an error about a mixed state) or to start the demo data over.
# Says what it will do and goes on only after the word `tak` on the standard input; then runs bin/seed-demo (APP_ENV=prod:
# --force-reset) in the api pod. The agent runs it only after the consent of the user in the conversation. It does not look at the
# state of the shop (open or closed) and does not change it.
#
# It refuses, with exit code 1 and before the question, while the Job demo-data-run of make generate is active (neither Complete nor
# Failed): the generator and the seed would reset and write the same data at once. A failed read of the Job refuses too.
#
# Usage: reinitialize.sh <user@address>      Environment: SSH_OPTS
# Exit codes: 0 done; 1 refused, not confirmed or a failure; 2 wrong arguments.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"
# shellcheck source=remote.sh
. "$here/remote.sh"

check_host reinitialize "${1:-}"

# ssh does not get the standard input, which holds the answer to the question. The Job with the types of its true conditions
# (Complete, Failed; none while it runs); nothing is printed when there is no Job.
run_path='{.metadata.name}{" "}{.status.conditions[?(@.status=="True")].type}'
if ! run_state="$(remote_root k3s kubectl -n shop get job demo-data-run --ignore-not-found -o "jsonpath='$run_path'" < /dev/null)"; then
  echo "reinitialize: could not read the Job demo-data-run, so nothing was changed" >&2
  exit 1
fi
run_active="$(printf '%s\n' "$run_state" | awk 'NF { active = 1; for (i = 2; i <= NF; i++) if ($i == "Complete" || $i == "Failed") active = 0 } END { print active + 0 }')"
if [ "$run_active" = 1 ]; then
  echo "reinitialize: refused, the Job demo-data-run of make generate is active (it writes the same data); nothing was changed." >&2
  echo "reinitialize: wait until it ends (make status shows it)" >&2
  exit 1
fi
cat << EOF2
reinitialize: on $host, in the api pod of the namespace shop:
  - WIPES the products, prices, promotions, stocks and orders of the shop (bin/seed-demo with --force-reset, as in production);
  - loads the demo data again and purges the caches of the store.
  Accounts in Keycloak are not touched. The data that is wiped cannot be brought back.
EOF2
printf 'reinitialize: type tak to go on: '
answer=""
read -r answer || true
echo
if [ "$answer" != tak ]; then
  echo "reinitialize: not confirmed (no 'tak'), nothing changed" >&2
  exit 1
fi
remote_root k3s kubectl -n shop exec deploy/api -- bin/seed-demo
echo "reinitialize: done"
