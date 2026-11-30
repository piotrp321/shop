// The overload run of PERF-3 (docs/features/overload-protection/spec.md, K3-K5, K7, K9): cold listings at a constant rate,
// through the store or straight to the API, next to a checkout at a constant rate through the server of the checkout
// (CHECKOUT_URL), while load/overload.sh breaks a service of the stack. Every listing is classified by its answer; the
// distribution in time (5 s buckets, the maximum) is computed by load/overload_report.py from the points k6 writes
// (K6_OUT=json=...), so this script only tags the requests and writes /out/overload.json with the totals.
// Exit code (k6): 0 the run took place; 99 a threshold failed: the generator dropped iterations of the checkout (no free
// virtual user when one was due, an "unsent" checkout), which the report shows as a failure of the criterion.
//
//   SHOP_URLS (required)          the file of baseline.py urls; one address per listing, so that every listing is cold
//   SHOP_URL_OFFSET (0)           where in that file the run starts (a later run must not repeat the addresses of an earlier one)
//   LISTING_TARGET (store)        store: the listing pages of the store (STORE_URL); api: the endpoints of the API (API_URL)
//   LISTING_RATE (15)             listings per second
//   LISTING_DROP_RATE (0)         more listings per second whose client gives up after 1 s (K7: clients that disconnect)
//   CHECKOUT_RATE (1)             checkouts per second (cart, order and the start of its payment through CHECKOUT_URL)
//   CHECKOUT_MAX_VUS (60)         virtual users the checkout may use; when none is free a due checkout is dropped
//   OVERLOAD_SECONDS (180)        the length of the run
//   LISTING_MAX_VUS (600)         virtual users of the listings
import http from 'k6/http';
import exec from 'k6/execution';
import { SharedArray } from 'k6/data';
import { Counter } from 'k6/metrics';
import { apiHost, apiUrl, number, storeHost, storeUrl, text } from './lib/config.js';
import { discover } from './lib/data.js';
import { checkout } from './lib/flows.js';
import { baseOptions, expectBusinessStatuses, newContext, nextIp } from './lib/http.js';
import { iterationsDone, record } from './lib/metrics.js';

const target = text('LISTING_TARGET', 'store');
if (target !== 'store' && target !== 'api') {
  throw new Error(`LISTING_TARGET is store or api, got '${target}'`);
}
const listingRate = number('LISTING_RATE', 15);
const dropRate = number('LISTING_DROP_RATE', 0);
const checkoutRate = number('CHECKOUT_RATE', 1);
const seconds = number('OVERLOAD_SECONDS', 180);
const offset = number('SHOP_URL_OFFSET', 0);

const urls = new SharedArray('listings', () =>
  JSON.parse(open(text('SHOP_URLS')))
    .entries.filter((e) => e.target === target && e.kind !== 'product')
    .map((e) => e.path),
);
const needed = offset + Math.ceil((listingRate + dropRate) * seconds);
if (urls.length < needed) {
  throw new Error(`SHOP_URLS has ${urls.length} ${target} listings, the run needs ${needed} different ones (one per request, so that they are cold); generate more with baseline.py urls --listings`);
}

// One count per listing, tagged with its outcome (see outcomeOf): the totals of /out/overload.json.
const listings = new Counter('listing_outcomes');
const OUTCOMES = ['full', 'degraded', 'unavailable', 'refused', 'server_error', 'client_error', 'network'];

const open_ = (rate, exec_) => ({
  executor: 'constant-arrival-rate',
  rate,
  timeUnit: '1s',
  duration: `${seconds}s`,
  preAllocatedVUs: Math.min(50, number('LISTING_MAX_VUS', 600)),
  maxVUs: number('LISTING_MAX_VUS', 600),
  exec: exec_,
});

const scenarios = {
  checkout: { ...open_(checkoutRate, 'checkoutOnce'), preAllocatedVUs: 10, maxVUs: number('CHECKOUT_MAX_VUS', 60) },
};
if (listingRate > 0) {
  scenarios.listing = open_(listingRate, 'listing');
}
if (dropRate > 0) {
  scenarios.listing_drop = open_(dropRate, 'listingDrop');
}

const thresholds = {
  'dropped_iterations{scenario:checkout}': ['count==0'],
  'orders_placed{scenario:checkout}': [],
  'payments_started{scenario:checkout}': [],
};
for (const outcome of OUTCOMES) {
  thresholds[`listing_outcomes{outcome:${outcome}}`] = [];
}

export const options = { ...baseOptions, scenarios, thresholds };

// The outcome of a listing: the store says in `data-catalog-state` whether the page has its products and offers (`ok`), has
// the products without the offers (`degraded`) or is the page of an unavailable catalog (`unavailable`, R3); the API answers
// 200 with the page or 503 with Retry-After when it has no free place (R1, R2). Anything else is an error of its class.
export function outcomeOf(status, body, via) {
  if (status === 0) {
    return 'network';
  }
  if (via === 'store' && (status === 200 || status === 503) && typeof body === 'string') {
    const state = /data-catalog-state="(ok|degraded|unavailable)"/.exec(body);
    if (state !== null) {
      return { ok: 'full', degraded: 'degraded', unavailable: 'unavailable' }[state[1]];
    }
  }
  if (via === 'api' && status === 200) {
    return 'full';
  }
  if (via === 'api' && status === 503) {
    return 'refused';
  }
  if (status >= 500) {
    return 'server_error';
  }
  return status >= 400 ? 'client_error' : 'server_error';
}

function getListing(pool, timeout, flow) {
  // Each scenario has its own range of the file, so no address is read twice (the check of `needed` above).
  const start = offset + (flow === 'listing_drop' ? Math.ceil(listingRate * seconds) : 0);
  const path = urls[start + exec.scenario.iterationInTest];
  const base = target === 'store' ? storeUrl : apiUrl;
  const host = target === 'store' ? storeHost : apiHost;
  const headers = { 'CF-Connecting-IP': nextIp(pool), Accept: target === 'store' ? 'text/html' : 'application/json' };
  if (host !== '') {
    headers.Host = host;
  }
  const tags = { flow, kind: 'listing' };
  const res = http.get(base + path, { headers, tags: { ...tags, name: flow }, timeout });
  record(res, tags);
  const outcome = outcomeOf(res.status, res.body, target);
  listings.add(1, { ...tags, outcome });
  return outcome;
}

export function setup() {
  expectBusinessStatuses();
  return discover();
}

export function listing() {
  expectBusinessStatuses();
  getListing(24, '60s', 'listing');
}

export function listingDrop() {
  expectBusinessStatuses();
  getListing(25, '1s', 'listing_drop');
}

export function checkoutOnce(data) {
  expectBusinessStatuses();
  checkout(newContext(19), data);
  iterationsDone.add(1);
}

const countOf = (summary, name) => (summary.metrics[name] ? summary.metrics[name].values.count : 0);

export function handleSummary(summary) {
  const result = {
    target,
    listing_rate: listingRate,
    listing_drop_rate: dropRate,
    checkout_rate: checkoutRate,
    seconds,
    listings: Object.fromEntries(OUTCOMES.map((outcome) => [outcome, countOf(summary, `listing_outcomes{outcome:${outcome}}`)])),
    orders_placed: countOf(summary, 'orders_placed{scenario:checkout}'),
    payments_started: countOf(summary, 'payments_started{scenario:checkout}'),
    checkout_dropped: countOf(summary, 'dropped_iterations{scenario:checkout}'),
  };
  return {
    '/out/overload.json': JSON.stringify(result, null, 2),
    stdout: `${JSON.stringify(result)}\n`,
  };
}
