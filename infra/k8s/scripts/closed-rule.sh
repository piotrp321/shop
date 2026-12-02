#!/bin/sh
# For a measurement window: replaces the NetworkPolicy shop-closed of a closed shop with closed_rule_manifest of scripts/shop-closed.sh
# (the rule of make generate and Traefik on 8080 only: the login of the panel works), without touching the data:
# make -C infra/k8s closed-rule GENERATE_PROBE_URL='<url> ...' [GENERATE_PROBE_HOST='<host> ...'] KUBE_DIR=<directory>. No deployment
# writes the rule; the next make generate brings back its own rule without Traefik. Only after the consent of the user in the
# conversation that names the operation and the host.
#
# Refuses, without changes, when there is no rule (the shop is open: this target never closes it), make generate, make open or
# make reindex holds the lock demo-data-lock, or the cluster cannot be read. After the replacement the probe of the public addresses
# must still say closed (the rule lets Traefik reach only port 8080, not the API and the store).
#
# Exit codes: 0 replaced and closed; 1 refused (nothing changed) or failed; 2 wrong arguments or environment.
set -eu
set -f

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"
# shellcheck source=shop-closed.sh
. "$here/shop-closed.sh"

usage() {
  printf 'closed-rule: %s\n' "$1" >&2
  echo "closed-rule: usage: make -C infra/k8s closed-rule GENERATE_PROBE_URL='<url> ...' [GENERATE_PROBE_HOST='<host> ...'] KUBE_DIR=<directory>" >&2
  exit 2
}
refuse() {
  printf 'closed-rule: %s\n' "$*" >&2
  echo "closed-rule: nothing was changed" >&2
  exit 1
}
fail() {
  printf 'closed-rule: FAILED: %s\n' "$1" >&2
  exit 1
}

read_environment
exec < /dev/null

lock_read || refuse "cannot read the lock $lock_name"
[ -z "$lock_held_token" ] || refuse "the lock $lock_name is held by $lock_holder (make generate, make open or make reindex runs); $(lock_message)"
rule="$(kc get networkpolicy shop-closed --ignore-not-found -o name)" || refuse "cannot read the NetworkPolicy shop-closed"
[ -n "$rule" ] || refuse "there is no NetworkPolicy shop-closed: the shop is open, and this target only replaces the rule of a closed shop"
printf '%s' "$closed_rule_manifest" | kc replace -f - > /dev/null || fail "the NetworkPolicy shop-closed could not be replaced (make status shows the state of the shop)"
probe closed "$close_wait" || fail "the rule is replaced, but the probe does not say closed in $close_wait s: $probe_report (make status; make generate closes the shop again)"
echo "closed-rule: the rule shop-closed is the current one and the shop is closed: $probe_report"
