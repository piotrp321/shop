#!/bin/sh
# The part of `make -C infra/k8s test-accounts` (and of `status`) that runs in the Keycloak container (test-accounts.sh and
# status.sh pipe it to `kubectl exec ... sh -s`), with the kcadm of the image and the password of the administrator from
# the environment of the container (KC_CLI_PASSWORD, never an argument). Works on the test accounts of the panel of the
# realm backoffice only (docs/features/admin-totp/spec.md, T12): every one must exist and be in the group
# panel-test-accounts, or nothing changes.
#
#   test-accounts-keycloak.sh status   prints each account and whether it is enabled
#   test-accounts-keycloak.sh on       enables them
#   test-accounts-keycloak.sh off      disables them and ends their sessions (a refresh token stops working; an access token
#                                      already issued lasts until it expires)
# With the variable `password` set before this script (test-accounts.sh puts `password=<value>` in front of it on the
# standard input, never in an argument), on and off first set it as the password of each account.
#
# Exit codes: 0 done; 2 bad arguments; 3 a test account is missing or outside the group (nothing changed); other: a failure of
# kcadm (the message says which account; run it again).
set -eu

mode="${1:-}"
case "$mode" in
  status | on | off) ;;
  *) echo "test-accounts: usage: test-accounts-keycloak.sh status|on|off" >&2; exit 2 ;;
esac

kcadm="${KCADM:-/opt/keycloak/bin/kcadm.sh}"
server="${KEYCLOAK_URL:-http://localhost:8080}"
realm=backoffice
# The same logins as test_accounts of charts/shop/files/scripts/keycloak-config.sh (tests/test_test_accounts.py compares them).
accounts="test-admin test-support test-warehouse test-marketing"
group=/panel-test-accounts

umask 077
# The token of kcadm and the bodies live in files of this run only.
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
kc() { "$kcadm" "$@" --config "$work/kcadm.config"; }

KC_CLI_PASSWORD="$KC_BOOTSTRAP_ADMIN_PASSWORD" kc config credentials --server "$server" --realm master \
  --user "$KC_BOOTSTRAP_ADMIN_USERNAME" < /dev/null >/dev/null

# Every account is checked before the first change.
ids=""
for account in $accounts; do
  id="$(kc get users -r "$realm" -q "username=$account" -q exact=true --fields id --format csv --noquotes < /dev/null)"
  groups=""
  [ -z "$id" ] || groups="$(kc get "users/$id/groups" -r "$realm" --fields path --format csv --noquotes < /dev/null)"
  if ! printf '%s\n' "$groups" | grep -qx "$group"; then
    echo "test-accounts: $account is not a test account of the realm $realm (missing, or not in the group $group): nothing changed" >&2
    exit 3
  fi
  ids="$ids $account=$id"
done

for pair in $ids; do
  account="${pair%%=*}" id="${pair#*=}"
  case "$mode" in
    status)
      echo "$account enabled=$(kc get "users/$id" -r "$realm" --fields enabled --format csv --noquotes < /dev/null)"
      continue
      ;;
  esac
  if [ -n "${password:-}" ]; then
    printf '{"type": "password", "value": "%s", "temporary": false}' "$password" > "$work/password.json"
    if ! kc update "users/$id/reset-password" -r "$realm" -f - < "$work/password.json"; then
      echo "test-accounts: setting the password of $account failed (the password history rejects a value it had before); run it again" >&2
      exit 1
    fi
    echo "test-accounts: $account has the password of the Secret"
  fi
  if [ "$mode" = on ]; then
    kc update "users/$id" -r "$realm" -s enabled=true < /dev/null
    echo "test-accounts: $account enabled"
  else
    kc update "users/$id" -r "$realm" -s enabled=false < /dev/null
    kc create "users/$id/logout" -r "$realm" < /dev/null
    echo "test-accounts: $account disabled, its sessions ended"
  fi
done
