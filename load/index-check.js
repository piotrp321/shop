// The index check after the orders of Z1 (docs/features/perf-writes/spec.md, R11; W13 of docs/features/performance-program/plan.md):
// for every variant of the products ordered in the run, the offer read from the database (public /api/v1/product-offers, Cart) against
// the variant query of the index (lib/variant-query.js): the product found at the price of the offer if and only if the variant is
// purchasable. Repeated for the variants that do not agree yet until CHECK_TIMEOUT_SECONDS, the offer read again in every round (the
// expiry of the orders changes it). Public API only: no token. Writes nothing to the shop.
//
//   ORDERED_FILE (required)            the ordered products, a line `<productId> <slug>` each (the lines `ordered-product` that
//                                      steady.js with LOG_ORDERED=1 logs), e.g. /w/ordered.txt
//   INDEX_CHECK_RESULT                 the file of the result (JSON), e.g. /out/index-check.json
//   CHECK_TIMEOUT_SECONDS (300)        how long a variant may differ before it is a mismatch
//   CHECK_POLL_SECONDS (5)             the pause between two rounds
//   API_URL, API_HOST                  lib/admin.js: the API itself, not Varnish
//
// Exit code (k6): 0 every variant agreeing or skipped with a reason; 99 not (a mismatch, a variant that could not be checked, an error:
// every one in the log); 107 the run could not start (the file missing, malformed or without a product).
import { sleep } from 'k6';
import { Gauge } from 'k6/metrics';
import { getJson } from './lib/admin.js';
import { number, text } from './lib/env.js';
import { expectation, indexCheckVerdict, orderedProducts } from './lib/index-check-state.js';
import { findSync } from './lib/variant-query.js';

const orderedFile = text('ORDERED_FILE');
const resultFile = text('INDEX_CHECK_RESULT', '');
const timeoutSeconds = number('CHECK_TIMEOUT_SECONDS', 300);
const pollSeconds = number('CHECK_POLL_SECONDS', 5);
let content;
try {
  content = open(orderedFile);
} catch (error) {
  throw new Error(`the ordered products ${orderedFile} cannot be read: ${error.message}`);
}
const products = orderedProducts(content);

const OFFERS_AT_ONCE = 48;
const COUNTS = ['products', 'variants', 'agreeing', 'skipped', 'mismatches', 'unchecked', 'errors'];
const gauges = Object.fromEntries(COUNTS.map((name) => [name, new Gauge(`index_check_${name}`)]));
const passed = new Gauge('index_check_passed');

export const options = {
  scenarios: { check: { executor: 'per-vu-iterations', vus: 1, iterations: 1, maxDuration: `${timeoutSeconds + 30 * 60}s` } },
  userAgent: 'shop-load-k6',
  thresholds: { index_check_passed: ['value==1'] },
};

// productId -> variantId -> offer.
function offersOf(productIds) {
  const offers = {};
  for (let from = 0; from < productIds.length; from += OFFERS_AT_ONCE) {
    const ids = productIds.slice(from, from + OFFERS_AT_ONCE).map((id) => `productId=${id}`).join('&');
    for (const product of getJson(`/api/v1/product-offers?${ids}`).items) {
      offers[product.productId] = Object.fromEntries(product.variants.map((variant) => [variant.variantId, variant]));
    }
  }
  return offers;
}

// The variants of the ordered products with what the query needs, and the skipped ones counted by reason.
function variantsOf(counts, skipped) {
  const variants = [];
  for (const product of products) {
    const details = getJson(`/api/v1/products/${encodeURIComponent(product.slug)}`, null, true);
    if (details === null || details.id !== product.productId) {
      // Not published any more, or the slug of another product now: nothing of it can be asked through the public catalog.
      console.error(`index check: product ${product.productId} (${product.slug}) cannot be read from the catalog`);
      counts.errors += 1;
      continue;
    }
    counts.products += 1;
    for (const variant of details.variants) {
      variants.push({
        variantId: variant.variantId,
        productId: details.id,
        categoryId: details.breadcrumb.length > 0 ? details.breadcrumb[details.breadcrumb.length - 1].id : null,
        axes: details.variantAxes,
        values: variant.values,
        options: details.variantAxes.map((axis, i) => [axis, variant.values[i]]),
      });
    }
  }
  counts.variants = variants.length;
  return variants.filter((variant) => {
    if (variant.categoryId === null) {
      skipped['no category'] = (skipped['no category'] || 0) + 1;
      counts.skipped += 1;
      return false;
    }
    return true;
  });
}

// One round: the result of every variant {state: agreeing | skipped | mismatch | unchecked, detail}.
function round(variants, skipped) {
  const offers = offersOf([...new Set(variants.map((variant) => variant.productId))]);
  const out = new Map();
  for (const variant of variants) {
    const want = expectation(variant.axes, variant.values, (offers[variant.productId] || {})[variant.variantId]);
    if (want.skip) {
      out.set(variant.variantId, { state: 'skipped', detail: want.skip });
      continue;
    }
    const query = findSync(variant, want.price);
    if (query.error) {
      out.set(variant.variantId, { state: 'unchecked', detail: query.error });
    } else if (query.beyondWindow) {
      out.set(variant.variantId, { state: 'unchecked', detail: `not found at ${want.price} while the total ${query.total} is beyond the window` });
    } else if (query.found !== want.found) {
      out.set(variant.variantId, {
        state: 'mismatch',
        detail: `${query.found ? 'found' : 'not found'} at ${want.price}, the offer is ${want.found ? 'purchasable' : 'not purchasable'}`,
      });
    } else {
      out.set(variant.variantId, { state: 'agreeing', detail: '' });
    }
  }
  for (const [, result] of out) {
    if (result.state === 'skipped') {
      skipped[result.detail] = (skipped[result.detail] || 0) + 1;
    }
  }
  return out;
}

export default function () {
  passed.add(0);
  const started = Date.now();
  const counts = Object.fromEntries(COUNTS.map((name) => [name, 0]));
  const skipped = {};
  const variants = variantsOf(counts, skipped);
  const deadline = Date.now() + timeoutSeconds * 1000;
  let pending = variants;
  const last = new Map();
  while (pending.length > 0) {
    let results;
    try {
      results = round(pending, skipped);
    } catch (error) {
      // An error of the API in the reads of the offers: the round is repeated until the timeout.
      console.error(`index check: ${error.message}`);
      results = new Map(pending.map((variant) => [variant.variantId, { state: 'unchecked', detail: error.message }]));
    }
    const still = [];
    for (const variant of pending) {
      const result = results.get(variant.variantId);
      if (result.state === 'agreeing') {
        counts.agreeing += 1;
      } else if (result.state === 'skipped') {
        counts.skipped += 1;
      } else {
        still.push(variant);
        last.set(variant.variantId, result);
      }
    }
    pending = still;
    if (pending.length === 0 || Date.now() >= deadline) {
      break;
    }
    sleep(pollSeconds);
  }
  for (const variant of pending) {
    const result = last.get(variant.variantId);
    counts[result.state === 'mismatch' ? 'mismatches' : 'unchecked'] += 1;
    console.error(`index check: variant ${variant.variantId} (product ${variant.productId}) ${result.state}: ${result.detail}`);
  }
  for (const name of COUNTS) {
    gauges[name].add(counts[name]);
  }
  const verdict = indexCheckVerdict(counts);
  passed.add(verdict.passed ? 1 : 0);
  console.log(
    `index check: ${counts.products} products, ${counts.variants} variants: ${counts.agreeing} agreeing, ${counts.skipped} skipped ${JSON.stringify(skipped)}, ${counts.mismatches} mismatches, ${counts.unchecked} unchecked, ${counts.errors} errors in ${((Date.now() - started) / 1000).toFixed(1)} s`,
  );
}

export function handleSummary(summary) {
  const value = (name) => (summary.metrics[name] && summary.metrics[name].values.value !== undefined ? summary.metrics[name].values.value : undefined);
  const counts = Object.fromEntries(COUNTS.map((name) => [name, value(`index_check_${name}`)]));
  const verdict = indexCheckVerdict(counts);
  const finished = COUNTS.every((name) => counts[name] !== undefined);
  const result = {
    orderedProducts: products.length,
    finished,
    counts: finished ? counts : null,
    verdict: finished ? verdict : { passed: false, reasons: ['the check did not run to its end'] },
  };
  const out = {
    stdout: `\nIndex check: ${result.verdict.passed ? 'every variant of the ordered products agrees with its offer' : `NOT PASSED: ${result.verdict.reasons.join('; ')}`}\n`,
  };
  if (resultFile !== '') {
    out[resultFile] = JSON.stringify(result, null, 2);
  }
  return out;
}
