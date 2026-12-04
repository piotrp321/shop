#!/bin/sh
# Closes the shop: makes the NetworkPolicy shop-closed (closed_rule_manifest of scripts/shop-closed.sh; replaces one that is there) and
# checks with the probe that the public addresses answer 502:
# make -C infra/k8s close GENERATE_PROBE_URL='<url> ...' [GENERATE_PROBE_HOST='<host> ...'] KUBE_DIR=<directory>. Keycloak, the panel
# and imgproxy stay reachable through Traefik on 8080 (the login of the panel works), the API and the store are shut. It touches no
# data and no Job and has no precondition; make open opens the shop again. Only after the consent of the user in the conversation that
# names the operation and the host.
#
# Environment: as for open.sh, GENERATE_CLOSE_WAIT (120) instead of GENERATE_OPEN_WAIT.
#
# Exit codes: 0 closed; 1 the rule could not be made or the probe does not say closed; 2 wrong arguments or environment.
set -eu
set -f

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"
# shellcheck source=shop-closed.sh
. "$here/shop-closed.sh"

usage() {
  printf 'close: %s\n' "$1" >&2
  echo "close: usage: make -C infra/k8s close GENERATE_PROBE_URL='<url> ...' [GENERATE_PROBE_HOST='<host> ...'] KUBE_DIR=<directory>" >&2
  exit 2
}
fail() {
  printf 'close: FAILED: %s\n' "$1" >&2
  exit 1
}

read_environment
read_probe_environment
exec < /dev/null

rule="$(kc get networkpolicy shop-closed --ignore-not-found -o name)" || fail "cannot read the NetworkPolicy shop-closed"
if [ -n "$rule" ]; then
  printf '%s' "$closed_rule_manifest" | kc replace -f - > /dev/null || fail "the NetworkPolicy shop-closed could not be replaced (make status shows the state of the shop)"
else
  printf '%s' "$closed_rule_manifest" | kc create -f - > /dev/null || fail "the NetworkPolicy shop-closed could not be made (make status shows the state of the shop)"
fi
probe closed "$close_wait" || fail "the rule is made, but the probe does not say closed in $close_wait s: $probe_report (make status)"
echo "close: the shop is closed: $probe_report"
