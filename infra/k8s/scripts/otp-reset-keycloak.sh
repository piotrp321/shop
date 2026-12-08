#!/bin/sh
# The part of `make -C infra/k8s otp-reset` that runs in the Keycloak container (otp-reset.sh pipes it to
# `kubectl exec ... sh -s`), with the kcadm of the image and the password of the administrator from the environment of
# the container (KC_CLI_PASSWORD, never an argument). Removes the OTP credentials of the user <login> of the realm
# backoffice and ends the sessions of the account (docs/features/admin-totp/spec.md, T7): an account without the
# exemption sets up TOTP again at its next login. The exemption (role totp-exempt) and the other credentials stay; the
# global switch of TOTP does not matter. Prints no secret.
#
# Usage: otp-reset-keycloak.sh <login>
# Exit codes: 0 reset (also when the account had no OTP); 2 bad arguments; 3 no such user; other: a failure of kcadm.
set -eu

login="${1:-}"
if [ -z "$login" ]; then
  echo "otp-reset: usage: otp-reset-keycloak.sh <login>" >&2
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

id="$(kc get users -r "$realm" -q "username=$login" -q exact=true --fields id --format csv --noquotes)"
if [ -z "$id" ]; then
  echo "otp-reset: no user $login in the realm $realm: nothing changed" >&2
  exit 3
fi

credentials="$(kc get "users/$id/credentials" -r "$realm" --fields id,type --format csv --noquotes)"
removed=0
for line in $credentials; do
  [ "${line#*,}" = otp ] || continue
  if ! kc delete "users/$id/credentials/${line%%,*}" -r "$realm"; then
    echo "otp-reset: removing an OTP credential of the user $login failed after $removed removed; run it again" >&2
    exit 1
  fi
  removed=$((removed + 1))
done

# A session made with the old device must not outlive the reset.
kc create "users/$id/logout" -r "$realm"
echo "otp-reset: removed $removed OTP credential(s) of the user $login and ended its sessions"
echo "otp-reset: without the exemption the account sets up TOTP at its next login"
