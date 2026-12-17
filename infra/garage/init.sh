#!/bin/sh
# Idempotent Garage bootstrap: node layout, S3 keys import, buckets, permissions and the public sitemap bucket.
# CORS of the export and import buckets is set by the API (`backoffice:transfers:setup`): the Garage CLI cannot set it.
# Secrets come from the environment (.env.local).
set -eu

ADMIN_URL="http://garage:3903"
BUCKETS="product-images product-images-test sitemaps sitemaps-test exports exports-test imports imports-test"

# Wait for the admin API and read the node id.
node_id=""
for _ in $(seq 1 60); do
  node_id="$(wget -qO- --header "Authorization: Bearer ${GARAGE_ADMIN_TOKEN}" "${ADMIN_URL}/v2/GetClusterStatus" 2>/dev/null \
    | sed -n 's/.*"id": *"\([0-9a-f]\{64\}\)".*/\1/p' | head -n 1 || true)"
  [ -n "$node_id" ] && break
  sleep 1
done
[ -n "$node_id" ] || { echo "Garage admin API did not return a node id" >&2; exit 1; }

g() {
  garage -h "${node_id}@garage:3901" "$@"
}

# Layout: assign the single node once.
if g status | grep -q "NO ROLE ASSIGNED"; then
  version="$(g layout show | sed -n 's/.*[Cc]urrent cluster layout version: *\([0-9]\+\).*/\1/p' | head -n 1)"
  g layout assign -z dc1 -c 1G "$node_id"
  g layout apply --version "$(( ${version:-0} + 1 ))"
fi

# The S3 key of the API (reads and writes every bucket, owns only those of the CSV transfers: it sets their CORS) and the
# key of imgproxy, which only reads the originals of the product images.
if ! g key info "$GARAGE_ACCESS_KEY_ID" >/dev/null 2>&1; then
  g key import --yes -n shop "$GARAGE_ACCESS_KEY_ID" "$GARAGE_SECRET_ACCESS_KEY"
fi
if ! g key info "$IMGPROXY_GARAGE_ACCESS_KEY_ID" >/dev/null 2>&1; then
  g key import --yes -n imgproxy "$IMGPROXY_GARAGE_ACCESS_KEY_ID" "$IMGPROXY_GARAGE_SECRET_ACCESS_KEY"
fi

for bucket in $BUCKETS; do
  if ! g bucket info "$bucket" >/dev/null 2>&1; then
    g bucket create "$bucket"
  fi
  g bucket allow --read --write "$bucket" --key "$GARAGE_ACCESS_KEY_ID"
  # Owner (the bucket's configuration) only where the API sets CORS; denied elsewhere, also when an older run granted it.
  case "$bucket" in
    exports | exports-test | imports | imports-test) g bucket allow --owner "$bucket" --key "$GARAGE_ACCESS_KEY_ID" ;;
    *) g bucket deny --owner "$bucket" --key "$GARAGE_ACCESS_KEY_ID" ;;
  esac
  case "$bucket" in
    product-images | product-images-test) g bucket allow --read "$bucket" --key "$IMGPROXY_GARAGE_ACCESS_KEY_ID" ;;
  esac
  # The sitemaps are public: Varnish reads them through the web endpoint (port 3902).
  case "$bucket" in sitemaps) g bucket website --allow "$bucket" ;; esac
done

echo "Garage ready"
