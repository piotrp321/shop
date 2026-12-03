#!/bin/sh
# Cloudflare Access in front of the panel off and on: `make -C infra/k8s access ON=0|1 [DOMAIN=<domain>]`. The Access
# application of admin.<domain> stays; ON=0 adds to it the policy shop-access-bypass (action Bypass, include Everyone: the
# panel is open to everyone, its login in Keycloak stays), ON=1 removes that policy. An existing policy (ON=0) or none (ON=1)
# is no change; no other policy is touched. Prints the state afterwards: `access: off` or `access: on`. ON=0 says what it
# will do and goes on only after the word `tak` on the standard input; ON=1 asks nothing.
#
# The API token (Account / Access: Apps and Policies / Edit) and the account id are read as data (nothing in the file is
# evaluated) from CLOUDFLARE_ENV_FILE (default ~/.config/shop/cloudflare.env, lines CLOUDFLARE_API_TOKEN=... and
# CLOUDFLARE_ACCOUNT_ID=...). The token reaches scripts/access.py (the calls of the API, in the Python image of tools.sh) on
# its standard input only: never in a command line, the output or a file.
# DOMAIN: default global.domain of environments/prod/values.yaml.
# Exit codes: 0 done; 1 not confirmed or a failure (access.py); 2 bad arguments, a missing file or variable (nothing changed).
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

on="${1:-}"
domain="${2:-}"
case "$on" in
  0 | 1) ;;
  *) echo "access: usage: make -C infra/k8s access ON=0|1 [DOMAIN=<domain>] (0: Access off, 1: Access on)" >&2; exit 2 ;;
esac
if [ -z "$domain" ]; then
  domain="$(sed -n '/^global:$/,/^[^ ]/s/^  domain: *//p' "$TOOLS_REPO/infra/k8s/environments/prod/values.yaml" | head -n 1)"
fi
case "$domain" in
  "" | -* | *[!a-z0-9.-]* | *..* | .* | *.) echo "access: no valid domain ('$domain'); set DOMAIN=<domain>" >&2; exit 2 ;;
esac
host="admin.$domain"

env_file="${CLOUDFLARE_ENV_FILE:-$HOME/.config/shop/cloudflare.env}"
if ! { [ -f "$env_file" ] && [ -r "$env_file" ]; }; then
  echo "access: $env_file does not exist or cannot be read (set CLOUDFLARE_ENV_FILE; lines CLOUDFLARE_API_TOKEN=... and CLOUDFLARE_ACCOUNT_ID=..., infra/k8s/README.md), nothing changed" >&2
  exit 2
fi
# The token never goes through a traced command (sh -x access.sh).
case "$-" in *x*) traced=1; set +x ;; *) traced="" ;; esac
token="" account=""
cr="$(printf '\r')"
while IFS= read -r line || [ -n "$line" ]; do
  line="${line%"$cr"}"
  value="${line#*=}"
  case "$value" in
    \"*\") value="${value#\"}"; value="${value%\"}" ;;
    \'*\') value="${value#\'}"; value="${value%\'}" ;;
  esac
  case "$line" in
    CLOUDFLARE_API_TOKEN=*) token="$value" ;;
    CLOUDFLARE_ACCOUNT_ID=*) account="$value" ;;
  esac
done < "$env_file"
line="" value=""
missing=""
case "$token" in "" | *[!A-Za-z0-9_-]*) missing="$missing CLOUDFLARE_API_TOKEN" ;; esac
case "$account" in "" | *[!a-f0-9]*) missing="$missing CLOUDFLARE_ACCOUNT_ID" ;; esac
[ -z "$traced" ] || set -x
if [ -n "$missing" ]; then
  echo "access: missing, empty or not valid in $env_file:$missing (the token: letters, digits, '-' and '_'; the account id: hex), nothing changed" >&2
  exit 2
fi

if [ "$on" = 0 ]; then
  cat <<EOT
access: in the Cloudflare account of $env_file:
  - adds to the Access application of $host the policy shop-access-bypass (action Bypass, include Everyone): the panel
    opens to everyone without the Access login; its login in Keycloak (password, TOTP) stays;
  - the application and its other policies stay as they are; an existing shop-access-bypass is no change.
  Access comes back with make -C infra/k8s access ON=1.
EOT
  printf 'access: type tak to go on: '
  answer=""
  read -r answer || true
  echo
  if [ "$answer" != tak ]; then
    echo "access: not confirmed (no 'tak'), nothing changed" >&2
    exit 1
  fi
fi

case "$-" in *x*) traced=1; set +x ;; *) traced="" ;; esac
status=0
printf '%s\n' "$token" | tools_run "$PYTHON_IMAGE" python -I scripts/access.py "$account" "$host" "$on" || status=$?
token=""
[ -z "$traced" ] || set -x
exit "$status"
