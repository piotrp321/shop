#!/bin/sh
# Run by scripts/smoke.sh in the Keycloak container (kubectl exec ... sh -s): prints the passwordPolicy of each realm
# given, one line `<realm> <policy>`, as kcadm reads it from the running Keycloak with the password of the administrator
# from the environment of the container (KC_CLI_PASSWORD, never an argument). Exit code: not 0 when kcadm fails.
#
# Usage: password-policies.sh <realm>...
set -eu

kcadm=/opt/keycloak/bin/kcadm.sh
umask 077
config_dir="$(mktemp -d)"
trap 'rm -rf "$config_dir"' EXIT
config="$config_dir/kcadm.config"

KC_CLI_PASSWORD="$KC_BOOTSTRAP_ADMIN_PASSWORD" "$kcadm" config credentials --config "$config" --server http://localhost:8080 \
  --realm master --user "$KC_BOOTSTRAP_ADMIN_USERNAME" >/dev/null
for realm in "$@"; do
  # Assigned first: in an argument of printf a failing kcadm would not stop the script.
  policy="$("$kcadm" get "realms/$realm" --config "$config" --fields passwordPolicy --format csv --noquotes)"
  printf '%s %s\n' "$realm" "$policy"
done
