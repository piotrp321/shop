// Configuration of the Lighthouse measurement (`make lighthouse`, see run.sh and docs/features/lighthouse/spec.md).
// Mobile profile (the Lighthouse default: formFactor mobile, simulated throttling), 3 runs per address, reports only
// on the filesystem (never in a public LHCI storage). Only the SEO score blocks; the other thresholds warn.
// For the measurement the forwarder of this port leads to the HTML cache of the store (Varnish, e2e/entrypoint.sh), as
// visitors in the cluster get the pages; the address stays the one of STORE_URL, so the canonical links match.
const store = `http://localhost:${process.env.STORE_PORT ?? '3000'}`;

// Home page, a category listing and a product page of the demo data (apps/api/fixtures/catalog.yaml). The address of the product
// (/p<id>-<slug>) has the public id the database gave it, so run.sh reads it from the API into LIGHTHOUSE_PRODUCT_PATH first.
const product = process.env.LIGHTHOUSE_PRODUCT_PATH;
if (!/^\/p\d+-/.test(product ?? '')) {
  throw new Error('LIGHTHOUSE_PRODUCT_PATH is not set to the address of the product (/p<id>-<slug>); run the measurement with `make lighthouse`');
}
const paths = ['/', '/turystyka/biwak/namioty', product];

// `aggregationMethod: median` is explicit: the default (optimistic) takes the best run of the three.
const median = 'median';

module.exports = {
  ci: {
    collect: {
      url: paths.map((path) => `${store}${path}`),
      numberOfRuns: 3,
      settings: {
        // Chromium of the Playwright image (CHROME_PATH is set by run.sh); the container needs --no-sandbox.
        chromeFlags: '--headless=new --no-sandbox',
      },
    },
    assert: {
      assertions: {
        'categories:seo': ['error', { minScore: 0.9, aggregationMethod: median }],
        'categories:performance': ['warn', { minScore: 0.9, aggregationMethod: median }],
        'largest-contentful-paint': ['warn', { maxNumericValue: 2500, aggregationMethod: median }],
        'cumulative-layout-shift': ['warn', { maxNumericValue: 0.1, aggregationMethod: median }],
        'total-blocking-time': ['warn', { maxNumericValue: 200, aggregationMethod: median }],
      },
    },
    upload: {
      target: 'filesystem',
      outputDir: process.env.LIGHTHOUSE_RESULTS_DIR ?? '/app/lighthouse-results',
    },
  },
};
