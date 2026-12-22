// The one scenario of the shop (docs/features/performance-program/spec.md, "Scenariusz"): every path of the shop at once, each in a
// scenario of its own with an open-model executor (its own virtual users, so a slow path never holds back the rate of another one),
// at a rate given by the requirements and the profile. Writes /out/shop.json (SHOP_RESULT) and, with the output
// experimental-prometheus-rw, the same numbers to Grafana under the tag testid.
//
// Scenarios (SHOP_SCENARIOS, all by default) and their rate at the scale 1 (the required throughput, W9-W11) of the level SHOP_LEVEL
// (`ambitious`, the default: the figures below; `basic`: browse 50, api_listing 15, checkout 5, writes 50 as in the spec):
//   browse       150 pages/s of the store: listing 60% (category, search, half of it filtered), product page 30%, cart 10% (W10; W1, W3, W5)
//   api_listing  30 cold listings/s of the API itself, not Varnish, from the mix of category, phrase, option, price, sort and page (W1, W9)
//   checkout     20 guest orders/s through the BFF of the store (W6, W11), on variants no other scenario changes
//   writes       50 writes/s through the API of the panel: the price +1 gr (read of the version first) or a receipt of 1 unit (W11, W16)
//   freshness    FRESHNESS_RATE probes/s (0.2): a price +1 gr, then the variant query until the index shows it (W16; the price only, not the stock)
//   spike        (profile spike) 100 cold listings of the API sent together at SPIKE_AT seconds (W8)
// The panel (W7) runs apart, with load/panel.js.
//
// Profiles (SHOP_PROFILE):
//   nominal   half of the required rate of every path for SHOP_SECONDS (600), with the thresholds of W1, W3, W5, W6 and W16
//   capacity  without CAPACITY_SCALE: steps of CAPACITY_SCALES ("0.25 0.5 0.75 1 1.25 1.5", spaces or commas) of CAPACITY_STEP_SECONDS (180) each, no
//             thresholds (the numbers of every step are in the result, tag step); with CAPACITY_SCALE: that scale held for SHOP_SECONDS
//             (1800) with the thresholds (W9-W11)
//   overload  CAPACITY_SCALE (required, the measured throughput) x 0.7 for 120 s, x 2 for 300 s, x 0.7 for 300 s (W12; tag step 0, 1, 2)
//   spike     nominal with the spike scenario at SPIKE_AT (300)
//   soak      CAPACITY_SCALE x 0.7 for SHOP_SECONDS (7200), with the thresholds (W14)
// The proof that the rate was held is dropped_iterations == 0 of every scenario (a threshold in every profile with thresholds).
// W13 (the consistency of the data) is checked after the run by its own commands (the stage shop of infra/k8s/scripts/measure.sh).
//
//   STORE_URL, API_URL (the API itself), KEYCLOAK_URL, PANEL_TOKEN (the file of the panel session for the writes and the freshness; load/README.md "Token")
//   DISCOVER_PRODUCTS (60), DISCOVER_CHUNK_COUNT, DISCOVER_CHUNKS   the products of the run (lib/data.js); the pools below need
//                                  several hundred purchasable variants, e.g. DISCOVER_PRODUCTS=600 for nominal
//   POOL_FILE                      the pool of the product pages and the search phrases written by load/pool.js (without it: the
//                                  setup reads DISCOVER_PAGE_PRODUCTS (5000) of them, too few for TRAFFIC=realistic on a big catalog)
//   LOAD_SEED (1), RUN_SEED (0), TRAFFIC (realistic), ZIPF_S (0.9), BOT_SHARE (0.3)   the draws and the model of the traffic (lib/random.js,
//                                  lib/mix.js): LOAD_SEED is the state of the store (the pool and the ranking of the popularity), RUN_SEED only the
//                                  draws of the iterations (another RUN_SEED is another sample on the same ranking; 0 is the draws as before it)
//   WRITE_VARIANTS (default: 10 s of the highest write rate), FRESHNESS_VARIANTS (default: the probes of FRESHNESS_TIMEOUT_SECONDS + 10)
//   WRITE_PRICE_SHARE (0.5)        the share of the price changes among the writes; the rest are receipts
//   FRESHNESS_POLL_MS (1000), FRESHNESS_TIMEOUT_SECONDS (120)
//   SHOP_LEVEL (ambitious)         the level of the goals whose rates the scale 1 means: ambitious or basic (see the scenarios above)
//   SHOP_VUS_PER_RATE (2)          virtual users at most per iteration per second of a scenario (the budget of its response time, s):
//                                  every VU holds the data of the setup (about 6 MB), so 4 filled the 3 Gi of the pod of the stage shop at
//                                  nominal when the shop could not keep up; 2 s is still twice the p99 of every flow
//
// Exit code (k6): 0 every threshold held; 99 a threshold failed (the summary and the line `verdict:` say which); 107 the setup failed.
import http from 'k6/http';
import exec from 'k6/execution';
import { check, sleep } from 'k6';
import { Counter, Trend } from 'k6/metrics';
import { number, text, apiUrl } from './lib/config.js';
import { MAIN_WAREHOUSE_ID } from './lib/warehouses.js';
import { categoryFacets, discover, pick, pickWeighted } from './lib/data.js';
import { cart, category, checkout, PAGE_FLOWS, product, search } from './lib/flows.js';
import { apiParams, PanelSession } from './lib/admin.js';
import { baseOptions, expectBusinessStatuses, newContext, nextIp } from './lib/http.js';
import { iterationsDone, record } from './lib/metrics.js';
import { counter, figures, reportOn, table } from './lib/summary.js';
import { checkPool, listingPage, pickCategory, searchPhrase, uniformPriceWindow } from './lib/mix.js';
import { iterationRandom, seeded, shuffled } from './lib/random.js';
import { findSync } from './lib/variant-query.js';
import { RESULT_WINDOW } from './lib/write-state.js';

const LEVELS = {
  ambitious: { browse: 150, api_listing: 30, checkout: 20, writes: 50 },
  basic: { browse: 50, api_listing: 15, checkout: 5, writes: 50 },
};
const level = text('SHOP_LEVEL', 'ambitious');
if (!Object.prototype.hasOwnProperty.call(LEVELS, level)) {
  throw new Error(`SHOP_LEVEL must be one of ${Object.keys(LEVELS).join(', ')}, got '${level}'`);
}
const REQUIRED = LEVELS[level];
const PROFILES = ['nominal', 'capacity', 'overload', 'spike', 'soak'];
const profile = text('SHOP_PROFILE', 'nominal');
if (!PROFILES.includes(profile)) {
  throw new Error(`SHOP_PROFILE must be one of ${PROFILES.join(', ')}, got '${profile}'`);
}
const ALL = ['browse', 'api_listing', 'checkout', 'writes', 'freshness'];
const enabled = text('SHOP_SCENARIOS', ALL.join(' ')).split(/[\s,]+/).filter((name) => name !== '');
for (const name of enabled) {
  if (!ALL.includes(name)) {
    throw new Error(`SHOP_SCENARIOS names an unknown scenario '${name}' (known: ${ALL.join(', ')})`);
  }
}
const capacityScale = __ENV.CAPACITY_SCALE === undefined || __ENV.CAPACITY_SCALE === '' ? null : number('CAPACITY_SCALE');
const freshnessRate = number('FRESHNESS_RATE', 0.2);
const freshnessPollMs = number('FRESHNESS_POLL_MS', 1000);
const freshnessTimeoutMs = number('FRESHNESS_TIMEOUT_SECONDS', 120) * 1000;
const priceShare = number('WRITE_PRICE_SHARE', 0.5);
const vusPerRate = number('SHOP_VUS_PER_RATE', 2);
const spikeAt = number('SPIKE_AT', 300);

// The plan of the rate: [scale, seconds] parts, each held after a ramp of RAMP_SECONDS from the previous one (the first starts at
// its rate). steps: whether every part is a step of its own in the result (tag step).
const RAMP_SECONDS = 10;
function plan() {
  const needCapacity = () => {
    if (capacityScale === null) {
      throw new Error(`SHOP_PROFILE=${profile} needs CAPACITY_SCALE: the measured throughput as a share of the required one (e.g. 0.8)`);
    }
    return capacityScale;
  };
  switch (profile) {
    case 'capacity':
      if (capacityScale !== null) {
        return { parts: [[capacityScale, number('SHOP_SECONDS', 1800)]], steps: false, thresholds: true };
      }
      return {
        parts: text('CAPACITY_SCALES', '0.25 0.5 0.75 1 1.25 1.5').split(/[\s,]+/).filter((s) => s !== '').map((s) => [Number(s), number('CAPACITY_STEP_SECONDS', 180)]),
        steps: true,
        thresholds: false,
      };
    case 'overload': {
      const scale = needCapacity();
      return { parts: [[scale * 0.7, 120], [scale * 2, 300], [scale * 0.7, 300]], steps: true, thresholds: false };
    }
    case 'soak':
      return { parts: [[needCapacity() * 0.7, number('SHOP_SECONDS', 7200)]], steps: false, thresholds: true };
    default:
      return { parts: [[0.5, number('SHOP_SECONDS', 600)]], steps: false, thresholds: true };
  }
}
const PLAN = plan();
PLAN.parts.forEach(([scale, seconds], i) => {
  if (!Number.isFinite(scale) || scale <= 0) {
    throw new Error(`a scale of the profile ${profile} is not a positive number: ${scale}`);
  }
  // A part after the first starts with the ramp from the previous rate, so it is longer than the ramp.
  if (!Number.isInteger(seconds) || seconds <= (i === 0 ? 0 : RAMP_SECONDS)) {
    throw new Error(`a part of the profile ${profile} lasts ${seconds} s: whole seconds above ${i === 0 ? 0 : RAMP_SECONDS}`);
  }
});
const STEP_SECONDS = PLAN.parts.map(([, seconds]) => seconds);
const TOTAL_SECONDS = STEP_SECONDS.reduce((a, b) => a + b, 0);
const peakScale = Math.max(...PLAN.parts.map(([scale]) => scale));

// The step of the plan the moment belongs to (by the time since the start of the scenario), or undefined without steps and during the
// ramp at the start of a step (the rate is between two steps then: it counts in no step).
function stepNow() {
  if (!PLAN.steps) {
    return undefined;
  }
  let elapsed = (Date.now() - exec.scenario.startTime) / 1000;
  for (let i = 0; i < STEP_SECONDS.length; i += 1) {
    if (elapsed < STEP_SECONDS[i]) {
      return i > 0 && elapsed < RAMP_SECONDS ? undefined : i;
    }
    elapsed -= STEP_SECONDS[i];
  }
  return STEP_SECONDS.length - 1;
}
// The seconds a step holds its rate (the ramp at its start left out), the time its figures count.
const heldSeconds = (i) => STEP_SECONDS[i] - (i > 0 ? RAMP_SECONDS : 0);

// The rate per 10 s, a whole number (k6 takes no fraction of an iteration): 0.1 iteration per second is the finest step.
const TIME_UNIT_SECONDS = 10;
const per10s = (perSecond, scale) => Math.round(perSecond * scale * TIME_UNIT_SECONDS);

function arrival(perSecond, fn) {
  const stages = [];
  PLAN.parts.forEach(([scale, seconds], i) => {
    const target = per10s(perSecond, scale);
    if (i === 0) {
      stages.push({ target, duration: `${seconds}s` });
    } else {
      stages.push({ target, duration: `${RAMP_SECONDS}s` }, { target, duration: `${seconds - RAMP_SECONDS}s` });
    }
  });
  const peak = perSecond * peakScale;
  const maxVUs = Math.max(20, Math.ceil(peak * vusPerRate));
  return {
    executor: 'ramping-arrival-rate',
    startRate: per10s(perSecond, PLAN.parts[0][0]),
    timeUnit: `${TIME_UNIT_SECONDS}s`,
    stages,
    // Two VUs per iteration a second are ready at the start: a VU started during the run comes late and its iteration is dropped.
    preAllocatedVUs: Math.min(maxVUs, Math.max(5, Math.ceil(peak * 2))),
    maxVUs,
    exec: fn,
    tags: { profile },
  };
}

const scenarios = {};
if (enabled.includes('browse')) scenarios.browse = arrival(REQUIRED.browse, 'browse');
if (enabled.includes('api_listing')) scenarios.api_listing = arrival(REQUIRED.api_listing, 'apiListing');
if (enabled.includes('checkout')) scenarios.checkout = arrival(REQUIRED.checkout, 'checkoutOne');
if (enabled.includes('writes')) scenarios.writes = arrival(REQUIRED.writes, 'writeOne');
if (enabled.includes('freshness')) {
  // Not scaled: a probe takes up to FRESHNESS_TIMEOUT_SECONDS, so the users are the probes of that time.
  scenarios.freshness = {
    executor: 'constant-arrival-rate',
    rate: Math.max(1, Math.round(freshnessRate * 100)),
    timeUnit: '100s',
    duration: `${TOTAL_SECONDS}s`,
    preAllocatedVUs: Math.ceil(freshnessRate * (freshnessTimeoutMs / 1000 + 10)) + 2,
    maxVUs: Math.ceil(freshnessRate * (freshnessTimeoutMs / 1000 + 10)) + 10,
    exec: 'freshnessProbe',
    tags: { profile },
  };
}
if (profile === 'spike') {
  scenarios.spike = { executor: 'shared-iterations', vus: 100, iterations: 100, startTime: `${spikeAt}s`, maxDuration: '60s', exec: 'spikeListing', tags: { profile } };
}

const freshness = new Trend('freshness_price', true);
const freshnessTimeouts = new Counter('freshness_timeouts');
const freshnessUndecided = new Counter('freshness_undecided');
const writeRefusals = new Counter('write_refusals');

// The thresholds of W1-W7 by the tag flow (the p50, p95 and p99 of the spec), of W8, of W16 and the proof of the rate.
const LIMITS = {
  W1: ['med<200', 'p(95)<500', 'p(99)<1000'],
  W3: ['med<80', 'p(95)<250', 'p(99)<500'],
  W5: ['med<50', 'p(95)<150', 'p(99)<300'],
  W6: ['med<150', 'p(95)<500', 'p(99)<1000'],
};
const FLOW_LIMITS = {
  category: 'W1', category_filtered: 'W1', search: 'W1', search_filtered: 'W1', api_listing: 'W1',
  product: 'W3',
  cart_add: 'W5', cart_read: 'W5', cart_page: 'W5', checkout_cart: 'W5',
  checkout: 'W6',
};
const FLOWS = [...Object.keys(FLOW_LIMITS), ...PAGE_FLOWS, 'price_read', 'price_change', 'receipt'];
const thresholds = {};
reportOn(thresholds, [...Object.keys(scenarios).map((name) => `scenario:${name}`), ...FLOWS.map((flow) => `flow:${flow}`), ...(PLAN.steps ? STEP_SECONDS.map((_, i) => `step:${i}`) : [])]);
for (const name of Object.keys(scenarios)) {
  thresholds[`dropped_iterations{scenario:${name}}`] = PLAN.thresholds ? ['count==0'] : [];
}
thresholds['write_refusals'] = [];
thresholds['freshness_undecided'] = [];
thresholds['rate_limited_429'] = [];
if (PLAN.thresholds) {
  // 409 and 429 are not in http_req_failed (expectBusinessStatuses): a refused write, a limited request or a probe without an answer
  // means the required load was not served, so each fails the run.
  thresholds['write_refusals'] = ['count==0'];
  thresholds['freshness_undecided'] = ['count==0'];
  thresholds['rate_limited_429'] = ['count==0'];
  for (const [flow, limit] of Object.entries(FLOW_LIMITS)) {
    thresholds[`http_req_duration{flow:${flow}}`] = LIMITS[limit];
  }
  thresholds['http_req_failed'] = ['rate==0'];
  thresholds['freshness_price'] = ['p(95)<10000', 'p(99)<60000'];
  thresholds['freshness_timeouts'] = ['count==0'];
}
if (profile === 'spike') {
  thresholds['http_req_duration{scenario:spike}'] = ['max<2000'];
  thresholds['checks{scenario:spike}'] = ['rate==1'];
}

export const options = {
  ...baseOptions,
  scenarios,
  thresholds,
  // The setup reads DISCOVER_PRODUCTS products one by one and probes the variants of freshness.
  setupTimeout: '15m',
};

// The variants of the run in three pools no two scenarios share: freshness (probes whose query is decidable at the start), writes and
// checkout (whose expected total would break on a price changed by a write: 409 cart-changed ends the run).
export function setup() {
  expectBusinessStatuses();
  const data = discover();
  if (enabled.includes('browse')) {
    checkPool(data);
  }
  const variants = shuffled(data.variants, seeded('setup', 'variants'));
  // The price of a variant in an active promotion is locked (409): such variants are written by no scenario, only bought.
  const unlocked = variants.filter((variant) => !variant.promoted);
  const locked = variants.filter((variant) => variant.promoted);
  const wantFreshness = enabled.includes('freshness') ? number('FRESHNESS_VARIANTS', Math.ceil(freshnessRate * (freshnessTimeoutMs / 1000 + 10))) : 0;
  const wantWrites = enabled.includes('writes') ? number('WRITE_VARIANTS', Math.ceil(REQUIRED.writes * peakScale * 10)) : 0;
  const fresh = [];
  while (fresh.length < wantFreshness && unlocked.length > 0) {
    const candidate = unlocked.shift();
    if (candidate.categoryId === null) {
      continue;
    }
    const atStart = findSync(candidate, candidate.gross);
    if (atStart.error) {
      throw new Error(`setup: ${atStart.error}`);
    }
    if (atStart.found && atStart.total < RESULT_WINDOW) {
      fresh.push(candidate);
    }
  }
  if (fresh.length < wantFreshness) {
    throw new Error(`setup: ${fresh.length} of ${wantFreshness} variants for the freshness probes (a decidable query at the start); raise DISCOVER_PRODUCTS`);
  }
  const writes = unlocked.splice(0, wantWrites);
  const checkout = [...unlocked, ...locked];
  if (writes.length < wantWrites || (enabled.includes('checkout') && checkout.length < 20)) {
    throw new Error(`setup: ${data.variants.length} purchasable variants (${data.variants.length - locked.length} outside active promotions) are too few for ${wantFreshness} freshness probes, ${wantWrites} written ones and 20 for the checkout; raise DISCOVER_PRODUCTS`);
  }
  if (enabled.includes('writes') || enabled.includes('freshness')) {
    // The token works before the run starts: a wrong one ends the setup, not the run.
    new PanelSession().authorizationSync();
  }
  console.log(`setup: profile ${profile}, ${TOTAL_SECONDS} s, pools: freshness ${fresh.length}, writes ${writes.length}, checkout ${checkout.length}`);
  return { ...data, variants: data.variants, freshness: fresh, writes, checkout };
}

export function browse(data) {
  expectBusinessStatuses();
  const ctx = newContext(18, stepNow());
  switch (pickWeighted([['category', 30], ['search', 30], ['product', 30], ['cart', 10]], ctx.random)) {
    case 'category':
      category(ctx, data);
      break;
    case 'search':
      search(ctx, data);
      break;
    case 'product':
      product(ctx, data);
      break;
    default:
      cart(ctx, data);
  }
  iterationsDone.add(1);
}

export function checkoutOne(data) {
  expectBusinessStatuses();
  checkout(newContext(19, stepNow()), { ...data, variants: data.checkout });
  iterationsDone.add(1);
}

function tagsOf(flow, kind) {
  const step = stepNow();
  return step === undefined ? { flow, kind } : { flow, kind, step: String(step) };
}

function params(flow, kind, extra) {
  const base = apiParams(flow, extra);
  return { ...base, tags: { ...base.tags, ...tagsOf(flow, kind) } };
}

// Every sort of the listing of the API (its OpenAPI enum).
const SORTS = ['relevance', 'name', 'price_asc', 'price_desc', 'newest'];

// A listing of the API from the mix: a category of any level of the tree, a page size of 24 or 48, and at random a phrase
// of the mix (lib/mix.js), an option and a price window of the facets of the category (lib/facets.js), only the available ones,
// a sort and a page, deep ones included.
function listingPath(data) {
  const random = iterationRandom();
  const perPage = random() < 0.8 ? 24 : 48;
  const category = pickCategory(data.categoryLevels, random);
  const facets = categoryFacets(data, category);
  let query = `category=${category.id}&perPage=${perPage}`;
  const phrase = random() < 0.3;
  if (phrase) query += `&q=${encodeURIComponent(searchPhrase(data, random))}`;
  if (facets !== null && facets.options.length > 0 && random() < 0.3) {
    const [axis, values] = pick(facets.options, random);
    query += `&option=${encodeURIComponent(`${axis}:${pick(values, random)}`)}`;
  }
  if (facets !== null && facets.price !== null && random() < 0.2) {
    const [from, to] = uniformPriceWindow(facets.price, random);
    query += `&priceMin=${from * 100}&priceMax=${to * 100}`;
  }
  if (random() < 0.2) query += '&available=true';
  // relevance only with a phrase (400 without one).
  if (random() < 0.5) query += `&sort=${pick(phrase ? SORTS : SORTS.filter((sort) => sort !== 'relevance'), random)}`;
  const page = listingPage(perPage, random);
  if (page !== null) query += `&page=${page}`;
  return `/api/v1/products?${query}`;
}

function listing(data, pool) {
  const tags = tagsOf('api_listing', 'read');
  const res = http.get(`${apiUrl}${listingPath(data)}`, params('api_listing', 'read', { 'CF-Connecting-IP': nextIp(pool) }));
  record(res, tags);
  check(res, { 'api_listing answers 200': (r) => r.status === 200 }, tags);
}

export function apiListing(data) {
  expectBusinessStatuses();
  listing(data, 20);
  iterationsDone.add(1);
}

export function spikeListing(data) {
  expectBusinessStatuses();
  listing(data, 21);
}

// The panel session of this virtual user (every one renews its own access token with the refresh token of the run).
let panel = null;
function authorization() {
  if (panel === null) {
    panel = new PanelSession();
  }
  return panel.authorizationSync();
}

function refused(action, res) {
  writeRefusals.add(1, { action, status: String(res.status) });
}

// The price of the variant in the panel and its version, or null (the refusal counted).
function priceOf(variant, auth) {
  const res = http.get(`${apiUrl}/api/v1/admin/prices?productId=${variant.productId}`, params('price_read', 'write', { Authorization: auth }));
  record(res, tagsOf('price_read', 'write'));
  if (res.status !== 200) {
    refused('price_read', res);
    return null;
  }
  const items = res.json('items') || [];
  const listed = items.length > 0 ? (items[0].variants || []).find((v) => v.variantId === variant.variantId) : undefined;
  if (!listed || !listed.price) {
    writeRefusals.add(1, { action: 'price_read', status: 'no_price' });
    return null;
  }
  return listed.price;
}

// The price +1 gr: never below the price of the start, so the lowest price of 30 days does not change. The new gross, or null.
function raisePrice(variant, flowKind) {
  const auth = authorization();
  const price = priceOf(variant, auth);
  if (price === null) {
    return null;
  }
  const gross = price.gross + 1;
  const res = http.put(
    `${apiUrl}/api/v1/admin/variants/${variant.variantId}/price`,
    JSON.stringify({ gross, version: price.version }),
    params('price_change', flowKind, { Authorization: auth, 'Content-Type': 'application/json' }),
  );
  record(res, tagsOf('price_change', flowKind));
  if (res.status < 200 || res.status >= 300) {
    refused('price_change', res);
    return null;
  }
  return gross;
}

let receipts = 0;
function receipt(variant) {
  receipts += 1;
  const res = http.post(
    `${apiUrl}/api/v1/admin/variants/${variant.variantId}/stock/receipts`,
    JSON.stringify({ warehouseId: MAIN_WAREHOUSE_ID, quantity: 1, note: null }),
    params('receipt', 'write', { Authorization: authorization(), 'Content-Type': 'application/json', 'Idempotency-Key': `load-${exec.vu.idInTest}-${receipts}-${Date.now()}` }),
  );
  record(res, tagsOf('receipt', 'write'));
  if (res.status < 200 || res.status >= 300) {
    refused('receipt', res);
  }
}

// A write to the next variant of the pool in turn: a variant is written again only after the whole pool (WRITE_VARIANTS = 10 s of the
// highest rate), so two writes of one variant never race for its version.
export function writeOne(data) {
  expectBusinessStatuses();
  const variant = data.writes[exec.scenario.iterationInTest % data.writes.length];
  if (iterationRandom()() < priceShare) {
    raisePrice(variant, 'write');
  } else {
    receipt(variant);
  }
  iterationsDone.add(1);
}

// A probe of W16: the price +1 gr, then the variant query of the new price every FRESHNESS_POLL_MS until the index shows it. The
// pool is the probes of FRESHNESS_TIMEOUT_SECONDS + 10, so a probe of a variant has ended before the next one of it starts. A timeout
// is logged with the state of that moment: the new price and the old one in the index.
export function freshnessProbe(data) {
  expectBusinessStatuses();
  const variant = data.freshness[exec.scenario.iterationInTest % data.freshness.length];
  const gross = raisePrice(variant, 'freshness');
  if (gross === null) {
    return;
  }
  const start = Date.now();
  for (;;) {
    const seen = findSync(variant, gross);
    if (seen.error) {
      freshnessUndecided.add(1, { reason: 'error' });
      console.warn(`freshness: variant ${variant.variantId}: ${seen.error}`);
      return;
    }
    if (seen.found) {
      freshness.add(Date.now() - start);
      return;
    }
    if (seen.beyondWindow) {
      freshnessUndecided.add(1, { reason: 'window' });
      return;
    }
    if (Date.now() - start >= freshnessTimeoutMs) {
      freshnessTimeouts.add(1);
      const old = findSync(variant, gross - 1);
      console.warn(
        `freshness: variant ${variant.variantId} of product ${variant.productId}: the price ${gross} not in the index after ${Math.round((Date.now() - start) / 1000)} s (total ${seen.total}); the old price ${gross - 1} ${old.error ? `unknown (${old.error})` : old.found ? 'still shown' : 'not shown either'}`,
      );
      return;
    }
    sleep(freshnessPollMs / 1000);
  }
}

export function handleSummary(summary) {
  const seconds = TOTAL_SECONDS;
  // With thresholds the trend exists also without a probe: its zeros are no measurement.
  const trend = summary.metrics.freshness_price && summary.metrics.freshness_price.values.count > 0 ? summary.metrics.freshness_price.values : {};
  const result = {
    level,
    profile,
    seconds,
    plan: PLAN.parts.map(([scale, partSeconds]) => ({ scale, seconds: partSeconds, rates: Object.fromEntries(Object.entries(REQUIRED).map(([k, v]) => [k, Number((v * scale).toFixed(2))])) })),
    scenarios: Object.fromEntries(
      Object.keys(scenarios).map((name) => [name, { ...figures(summary, `scenario:${name}`, seconds), dropped_iterations: counter(summary, 'dropped_iterations', `scenario:${name}`) }]),
    ),
    flows: Object.fromEntries(FLOWS.map((flow) => [flow, figures(summary, `flow:${flow}`, seconds)])),
    steps: PLAN.steps ? STEP_SECONDS.map((_, i) => ({ step: i, scale: PLAN.parts[i][0], held_seconds: heldSeconds(i), ...figures(summary, `step:${i}`, heldSeconds(i)) })) : [],
    freshness: {
      probes: trend.count || 0,
      p50_ms: trend.med === undefined ? null : Math.round(trend.med),
      p95_ms: trend['p(95)'] === undefined ? null : Math.round(trend['p(95)']),
      p99_ms: trend['p(99)'] === undefined ? null : Math.round(trend['p(99)']),
      max_ms: trend.max === undefined ? null : Math.round(trend.max),
      timeouts: counter(summary, 'freshness_timeouts'),
      undecided: counter(summary, 'freshness_undecided'),
    },
    write_refusals: counter(summary, 'write_refusals'),
    orders_placed: counter(summary, 'orders_placed'),
    failed_thresholds: Object.entries(summary.metrics)
      .filter(([, metric]) => metric.thresholds && Object.values(metric.thresholds).some((t) => !t.ok))
      .map(([name, metric]) => `${name}: ${Object.entries(metric.thresholds).filter(([, t]) => !t.ok).map(([expression]) => expression).join(', ')}`),
  };
  const rows = [...Object.entries(result.scenarios).map(([name, f]) => [`scenario ${name}`, f]), ...Object.entries(result.flows).filter(([, f]) => f.requests > 0)];
  const stepRows = result.steps.map((s) => [`step ${s.step} (x${s.scale})`, s]);
  const verdict = !PLAN.thresholds
    ? `verdict: no thresholds in this profile (level ${level}); dropped iterations ${Object.entries(result.scenarios).map(([n, f]) => `${n} ${f.dropped_iterations}`).join(', ')}`
    : result.failed_thresholds.length === 0
      ? `verdict: every threshold held at the level ${level} (the rate held, W1, W3, W5, W6, W16)`
      : `verdict: FAILED at the level ${level}: ${result.failed_thresholds.join('; ')}`;
  const limited = counter(summary, 'rate_limited_429');
  const report =
    table(`Shop, level ${level}, profile ${profile}, ${seconds} s`, rows) +
    (stepRows.length > 0 ? table('Steps', stepRows) : '') +
    `\nfreshness of the price: ${result.freshness.probes} probes, p50 ${result.freshness.p50_ms} ms, p95 ${result.freshness.p95_ms} ms, p99 ${result.freshness.p99_ms} ms, timeouts ${result.freshness.timeouts}, undecided ${result.freshness.undecided}` +
    `\norders placed ${result.orders_placed}, refused writes ${result.write_refusals}, rate limited (429) ${limited}\n${verdict}\n`;
  return { stdout: report, [text('SHOP_RESULT', '/out/shop.json')]: JSON.stringify(result, null, 2) };
}
