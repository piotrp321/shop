#!/usr/bin/env bash
# The Lighthouse measurement of the store pages, started by e2e/entrypoint.sh for `make lighthouse` once the forwarders
# listen (see docs/features/lighthouse/spec.md). Exit codes: 1 for a warm-up answer other than 200 and for a
# measurement without manifest.json, otherwise the code of `lhci` (non-zero when the SEO assertion fails).
set -euo pipefail

cd /app
results="${LIGHTHOUSE_RESULTS_DIR:-/app/lighthouse-results}"
config=/app/lighthouse/lighthouserc.cjs

# The product page of the measurement: the demo product with this slug (apps/api/fixtures/catalog.yaml). Its address is
# /p<publicId>-<slug> and the public id is assigned by the database, so it is read from the API (the first product of that slug).
product_slug=namiot-turystyczny-norvane-biwak-2
LIGHTHOUSE_PRODUCT_PATH="$(curl -fsS --max-time 60 --get --data-urlencode "q=${product_slug//-/ }" "http://localhost:${API_PORT:-8000}/api/v1/products" |
  node -e "const page = JSON.parse(require('fs').readFileSync(0, 'utf8')); const p = page.items.find((item) => item.slug === process.argv[1]); if (p) console.log('/p' + p.publicId + '-' + p.slug)" "$product_slug" || true)"
if [ -z "$LIGHTHOUSE_PRODUCT_PATH" ]; then
  echo "lighthouse: the API lists no product with the slug $product_slug; is the demo data loaded (make seed)? The measurement was not started" >&2
  exit 1
fi
export LIGHTHOUSE_PRODUCT_PATH

# Addresses to measure: the single list is in the configuration.
mapfile -t urls < <(node -p "require('$config').ci.collect.url.join('\n')")

# Only the results of this run: the medians must not mix runs of different measurements.
mkdir -p "$results"
find "$results" -mindepth 1 -delete

# One request per address fills the HTML cache (Varnish) of the pages, so the runs measure a cached page.
for url in "${urls[@]}"; do
  status="$(curl -s -o /dev/null -w '%{http_code}' --max-time 120 "$url" || true)"
  if [ "$status" != "200" ]; then
    # curl prints 000 when it got no HTTP response at all.
    if [ "$status" = "000" ] || [ -z "$status" ]; then
      answer="did not answer"
    else
      answer="answered $status instead of 200"
    fi
    echo "lighthouse: warm-up of $url $answer; the measurement was not started" >&2
    exit 1
  fi
done

CHROME_PATH="$(node -e "import('@playwright/test').then(({ chromium }) => console.log(chromium.executablePath()))")"
export CHROME_PATH

status=0
npx lhci autorun --config="$config" --failOnUploadFailure || status=$?

# A failed report write must never give a green result, even when the assertions passed.
if [ ! -f "$results/manifest.json" ]; then
  echo "lighthouse: $results/manifest.json is missing after the measurement" >&2
  [ "$status" -ne 0 ] || status=1
fi

# The medians are informational: their exit code does not change the result of the measurement.
node /app/lighthouse/summary.mjs "$results" || true

exit "$status"
