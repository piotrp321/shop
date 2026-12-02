#!/bin/sh
# The part of `make -C infra/k8s otp-remove` that runs in the Keycloak container (otp-remove.sh pipes it to
# `kubectl exec ... sh -s`), with the kcadm of the image and the password of the administrator from the environment of
# the container (KC_CLI_PASSWORD, never an argument). Removes the pending action CONFIGURE_TOTP (other required actions
# stay) and the OTP credentials of the user <login> of the realm backoffice, so that the account logs in with the password
# only. It works only when the realm does not require TOTP: keycloak.backofficeOtp=conditional (the login flow is the
# built-in browser) or off (the OTP form of browser-otp is disabled). Otherwise it refuses: there the account would be
# made to set up TOTP again at the next login, which is also how TOTP comes back (keycloak.backofficeOtp: required).
# Prints no secret.
#
# Usage: otp-remove-keycloak.sh <login>
# Exit codes: 0 removed (or the account had no OTP); 2 bad arguments; 3 no such user; 4 the realm requires TOTP
# (nothing changed); other: a failure of kcadm.
set -eu

login="${1:-}"
if [ -z "$login" ]; then
  echo "otp-remove: usage: otp-remove-keycloak.sh <login>" >&2
  exit 2
fi

kcadm="${KCADM:-/opt/keycloak/bin/kcadm.sh}"
server="${KEYCLOAK_URL:-http://localhost:8080}"
realm=backoffice

umask 077
# The token of kcadm lives in a file of this run only.
config_dir="$(mktemp -d)"
trap 'rm -rf "$config_dir"' EXIT
config="$config_dir/kcadm.config"
kc() { "$kcadm" "$@" --config "$config"; }

KC_CLI_PASSWORD="$KC_BOOTSTRAP_ADMIN_PASSWORD" kc config credentials --server "$server" --realm master \
  --user "$KC_BOOTSTRAP_ADMIN_USERNAME" >/dev/null

flow="$(kc get "realms/$realm" --fields browserFlow --format csv --noquotes)"
otp_form=""
if [ "$flow" = browser-otp ]; then
  otp_form="$(kc get authentication/flows/browser-otp/executions -r "$realm" --fields providerId,requirement --format csv \
    --noquotes | sed -n 's/^auth-otp-form,//p')"
fi
if [ "$flow" != browser ] && [ "$otp_form" != DISABLED ]; then
  echo "otp-remove: the realm $realm requires TOTP from every account (login flow '$flow'): nothing changed." >&2
  echo "otp-remove: set keycloak.backofficeOtp: conditional or off in the values of the chart and deploy first." >&2
  exit 4
fi

id="$(kc get users -r "$realm" -q "username=$login" -q exact=true --fields id --format csv --noquotes)"
if [ -z "$id" ]; then
  echo "otp-remove: no user $login in the realm $realm: nothing changed" >&2
  exit 3
fi

# The pending CONFIGURE_TOTP would ask for TOTP at the next login in any flow; the other actions are kept.
actions="$(kc get "users/$id" -r "$realm" --fields requiredActions --format csv --noquotes)"
kept=""
pending=0
for action in $(printf '%s' "$actions" | tr ',' ' '); do
  if [ "$action" = CONFIGURE_TOTP ]; then
    pending=1
  else
    kept="$kept${kept:+,}\"$action\""
  fi
done
if [ "$pending" -eq 1 ]; then
  kc update "users/$id" -r "$realm" --merge -s "requiredActions=[$kept]"
  echo "otp-remove: removed the pending action CONFIGURE_TOTP of the user $login"
fi

credentials="$(kc get "users/$id/credentials" -r "$realm" --fields id,type --format csv --noquotes)"
removed=0
for line in $credentials; do
  [ "${line#*,}" = otp ] || continue
  if ! kc delete "users/$id/credentials/${line%%,*}" -r "$realm"; then
    echo "otp-remove: removing an OTP credential of the user $login failed after $removed removed; run it again" >&2
    exit 1
  fi
  removed=$((removed + 1))
done

if [ "$removed" -eq 0 ] && [ "$pending" -eq 0 ]; then
  echo "otp-remove: the user $login has no OTP: nothing changed"
elif [ "$removed" -eq 0 ]; then
  echo "otp-remove: the user $login has no OTP credential: the account logs in with the password only"
else
  echo "otp-remove: removed $removed OTP credential(s) of the user $login: the account logs in with the password only"
fi
echo "otp-remove: TOTP comes back with keycloak.backofficeOtp: required (set up at the next login of the account)"
