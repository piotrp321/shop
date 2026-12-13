#!/bin/bash
# Entrypoint of the Elasticsearch image of the shop: on every start (re)creates the users of the file realm and starts
# the original entrypoint of the official image. The users file lives in the container, not in the data volume, so an
# existing volume needs nothing; userdel before useradd makes a restart and a changed password idempotent.
# The superuser `elastic` takes ELASTIC_PASSWORD from the official entrypoint and is used by nothing routine.
set -euo pipefail

# Creates the user $1 with the role $2 and the password of the variable named $3; fails naming the variable (never its value).
add_user() {
  local user="$1" role="$2" variable="$3"
  if [ -z "${!variable:-}" ]; then
    echo "entrypoint: ${variable} is not set (the password of the Elasticsearch user '${user}'): set it in .env.local or the secret of the deployment." >&2
    exit 1
  fi
  # "User not found" of a first start is not an error; any other failure shows at useradd.
  /usr/share/elasticsearch/bin/elasticsearch-users userdel "$user" >/dev/null 2>&1 || true
  /usr/share/elasticsearch/bin/elasticsearch-users useradd "$user" -p "${!variable}" -r "$role" >/dev/null
}

if [ -z "${ELASTIC_PASSWORD:-}" ]; then
  echo "entrypoint: ELASTIC_PASSWORD is not set (the password of the Elasticsearch user 'elastic'): set it in .env.local or the secret of the deployment." >&2
  exit 1
fi
add_user shop shop_app ELASTICSEARCH_PASSWORD
add_user exporter shop_exporter ELASTICSEARCH_EXPORTER_PASSWORD

exec /usr/local/bin/docker-entrypoint.sh "$@"
