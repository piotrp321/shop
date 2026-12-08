#!/bin/sh
# The writes scenario (load/writes.js, load/README.md "Scenariusz zapisów"): price changes and stock receipts through the API of the
# panel, the freshness of the index and the consistency check, with k6 of load/k6.sh in a container.
#
#   WRITE_RATE=<writes per second> sh load/writes.sh
#
# The panel session is the one of the test account test-admin (e2e/support/kc_login.py staff --json): without API_URL the script
# logs it in itself, with API_URL it reads the file PANEL_TOKEN (for the server: make -C infra/k8s staff-token). The file is mounted
# read-only into the container, never written to the results. Without API_URL the run is against the stack of compose of this
# checkout (`make up`, `make seed`): k6 on its network, http://api (the API itself, not Varnish) and http://keycloak:8080. With API_URL (and KEYCLOAK_URL and SITEMAP_URL, the store whose sitemap lists the products; in the stack of compose http://store:3000) it is against those
# addresses from the default network of Docker (WRITES_NETWORK to change it); against the server only with the consent of the owner
# for that run. The other settings (WRITE_*, FRESHNESS_*, CHECK_*, API_HOST, SITEMAP_HOST, KEYCLOAK_HOST: the header of load/writes.js) are
# passed on when set. WRITES_OUT, an existing directory, gets the result writes.json (also of an interrupted run).
#
# Exit code: that of k6 (0 a measurement at the rate whose consistency check passed; 99 no such measurement: a write dropped from
# the rate, unanswered or with a 5xx, a freshness timeout, a refused write, a mismatch, an error of the run or a check that did not
# finish, the reasons in the line `verdict:`; 107 the run could not start: session, API, Keycloak, empty sample, settings; 105
# interrupted), or 2 when the environment is not fit (no Docker, no session, the stack not running, WRITES_OUT not a directory).
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=k6.sh
. "$here/k6.sh"

fail() { echo "writes: $1" >&2; exit 2; }

command -v docker > /dev/null 2>&1 || fail "docker is not installed"
out=""
if [ -n "${WRITES_OUT:-}" ]; then
  [ -d "$WRITES_OUT" ] || fail "WRITES_OUT is not a directory: $WRITES_OUT"
  out="$(cd "$WRITES_OUT" && pwd)"
fi

if [ -z "${API_URL:-}" ]; then
  api_container="$(docker compose ps -q api 2> /dev/null | head -n 1 || true)"
  [ -n "$api_container" ] || fail "the API of the stack is not running (make up and make seed first), and API_URL is not set"
  network="$(docker inspect --format '{{range $name, $_ := .NetworkSettings.Networks}}{{$name}}{{"\n"}}{{end}}' "$api_container" | head -n 1)"
  [ -n "$network" ] || fail "cannot find the network of the API container"
  API_URL=http://api
  SITEMAP_URL=${SITEMAP_URL:-http://store:3000}
  KEYCLOAK_URL=http://keycloak:8080
  if [ -z "${PANEL_TOKEN:-}" ]; then
    # The session of the test account, in a private directory removed at the end (also of an interrupted run).
    command -v python3 > /dev/null 2>&1 || fail "python3 is not installed"
    keycloak_port="$(docker compose port keycloak 8080 2> /dev/null | sed 's/.*://' || true)"
    admin_port="$(docker compose port admin 5173 2> /dev/null | sed 's/.*://' || true)"
    [ -n "$keycloak_port" ] && [ -n "$admin_port" ] || fail "Keycloak or the panel of the stack has no published port"
    secrets="$(mktemp -d)" || fail "cannot create a temporary directory"
    trap 'rm -rf "$secrets"' EXIT
    trap 'exit 130' INT TERM
    PANEL_TOKEN="$secrets/token.json"
    python3 -I "$here/../e2e/support/kc_login.py" staff --json --account test-admin --keycloak "http://localhost:$keycloak_port" \
      --admin "http://localhost:$admin_port" > "$PANEL_TOKEN" || fail "the test account test-admin could not log in (see above; the stack seeded with make seed?)"
  fi
else
  [ -n "${KEYCLOAK_URL:-}" ] || fail "KEYCLOAK_URL is required with API_URL"
  [ -n "${SITEMAP_URL:-}" ] || fail "SITEMAP_URL is required with API_URL (the store whose /sitemap.xml lists the products)"
  [ -n "${PANEL_TOKEN:-}" ] || fail "PANEL_TOKEN is required with API_URL: the file of the panel session (make -C infra/k8s staff-token, load/README.md \"Token\")"
  network="${WRITES_NETWORK:-bridge}"
fi
[ -r "$PANEL_TOKEN" ] || fail "PANEL_TOKEN is not a readable file: $PANEL_TOKEN"
token_dir="$(cd "$(dirname "$PANEL_TOKEN")" && pwd)"
token_name="$(basename "$PANEL_TOKEN")"

settings=""
for name in WRITE_RATE WRITE_SECONDS WRITE_SAMPLE WRITE_UNSTOCKED_SHARE WRITE_PRICE_PROBES WRITE_PRICE_SHARE WRITE_MAX_IN_FLIGHT \
  WRITE_DISCOVER_PRODUCTS WRITE_TIMEOUT_SECONDS WRITE_SEND_TOLERANCE_MS WRITE_STALL_TOLERANCE_MS FRESHNESS_POLL_MS \
  FRESHNESS_TIMEOUT_SECONDS CHECK_TIMEOUT_SECONDS CHECK_POLL_SECONDS API_HOST SITEMAP_HOST KEYCLOAK_HOST; do
  value="$(printenv "$name" || true)"
  [ -z "$value" ] || settings="$settings -e $name=$value"
done
[ -z "$out" ] || settings="$settings -e WRITES_RESULT=/out/writes.json"

echo "writes: k6 on the network $network, API $API_URL, Keycloak $KEYCLOAK_URL${out:+, result in $out/writes.json}"
# shellcheck disable=SC2086 # the settings are separate words (their values have no spaces)
k6_run "$network" "$out" writes.js -v "$token_dir:/token:ro" -e "PANEL_TOKEN=/token/$token_name" -e "API_URL=$API_URL" \
  -e "KEYCLOAK_URL=$KEYCLOAK_URL" -e "SITEMAP_URL=$SITEMAP_URL" $settings
