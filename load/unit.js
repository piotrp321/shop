// One path of the shop that writes, alone, at a constant rate below saturation: the rows cart and checkout of the unit cost
// (load/unit-cost.sh, docs/features/performance-program/spec.md, "Koszt jednostkowy"). The store pages read with baseline.py and
// the panel with panel.js; this script only adds the flows of lib/flows.js that change a cart.
//
//   UNIT_FLOW (required)   cart: add one unit, read the cart (/api/cart) and its page (/cart) of a new guest cart (W5);
//                          checkout: a guest order of one unit with the start of its payment (W6)
//   UNIT_DATA (required)   the file of the products and variants of the run; with UNIT_DATA_OUT the run only reads them from the
//                          API (lib/data.js discover) and writes them there, so that the measured runs read nothing in their setup
//                          (the counters of the unit cost would count it)
//   UNIT_RATE (10), UNIT_SECONDS (90)   iterations per second and the length (constant-arrival-rate)
//   STORE_URL, CHECKOUT_URL, API_URL, DISCOVER_PRODUCTS: lib/config.js, lib/data.js
// Writes /out/unit.json: the flow, the rate, the iterations, the requests, the failures and dropped iterations.
// Exit code (k6): 0 done (failures are in the result); 99 the rate was not held (dropped iterations); 107 the setup failed.
import exec from 'k6/execution';
import { number, text } from './lib/config.js';
import { discover } from './lib/data.js';
import { cart, checkout } from './lib/flows.js';
import { baseOptions, expectBusinessStatuses, newContext } from './lib/http.js';
import { iterationsDone } from './lib/metrics.js';
import { counter, figures, reportOn } from './lib/summary.js';

const FLOWS = { cart, checkout };
const dataOut = text('UNIT_DATA_OUT', '');
const flow = text('UNIT_FLOW', dataOut === '' ? undefined : 'cart');
if (!FLOWS[flow]) {
  throw new Error(`UNIT_FLOW must be one of ${Object.keys(FLOWS).join(', ')}, got '${flow}'`);
}
const rate = number('UNIT_RATE', 10);
const seconds = number('UNIT_SECONDS', 90);
const data = dataOut === '' ? open(text('UNIT_DATA')) : null;

const thresholds = { 'dropped_iterations{scenario:unit}': ['count==0'] };
reportOn(thresholds, ['scenario:unit']);

export const options = {
  ...baseOptions,
  scenarios: dataOut === ''
    ? { unit: { executor: 'constant-arrival-rate', rate, timeUnit: '1s', duration: `${seconds}s`, preAllocatedVUs: Math.max(5, Math.ceil(rate * 2)), maxVUs: Math.max(10, Math.ceil(rate * 10)), exec: 'iteration' } }
    : { discover: { executor: 'shared-iterations', iterations: 1, vus: 1, exec: 'noop' } },
  thresholds: dataOut === '' ? thresholds : {},
};

export function setup() {
  if (dataOut !== '') {
    return discover();
  }
  const read = JSON.parse(data);
  if (!Array.isArray(read.variants) || read.variants.length === 0) {
    exec.test.abort(`${text('UNIT_DATA')} has no purchasable variants; write it again with UNIT_DATA_OUT`);
  }
  return read;
}

export function noop() {}

export function iteration(setupData) {
  expectBusinessStatuses();
  FLOWS[flow](newContext(20), setupData);
  iterationsDone.add(1);
}

export function handleSummary(summary) {
  if (dataOut !== '') {
    return { stdout: `unit: the data of the run written to ${dataOut}\n`, [dataOut]: JSON.stringify(summary.setup_data) };
  }
  const result = {
    flow,
    rate,
    seconds,
    iterations: counter(summary, 'iterations_done', ''),
    dropped: counter(summary, 'dropped_iterations', 'scenario:unit'),
    failed_checks: summary.metrics.checks ? summary.metrics.checks.values.fails : 0,
    requests: figures(summary, 'scenario:unit', seconds),
  };
  return {
    stdout: `unit: ${flow} at ${rate}/s for ${seconds} s: ${result.iterations} iterations, ${result.requests.requests} requests, ${result.failed_checks} failed checks, ${result.dropped} dropped\n`,
    '/out/unit.json': JSON.stringify(result, null, 2),
  };
}
