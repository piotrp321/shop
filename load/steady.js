// The steady run: the read and cart scenarios at a constant rate (STEADY_RATE iterations per second, 70% of the saturation
// found by saturate.js) with a checkout of constant, limited concurrency running next to them (CHECKOUT_VUS virtual
// users, each starting the next checkout when the previous one ends). The concurrency is below half of the threads of
// FrankenPHP in the API (D18): the payment simulator runs in the API container, and the webhook of a payment is delivered
// to the same server that waits for the checkout. The result of the checkout at this concurrency is not a benchmark of the
// checkout and not a throughput of the system. Writes STEADY_RESULT.
// Exit code (k6): 0 a measurement at the rate; 99 no measurement at the rate: the generator dropped iterations of the read
// scenario (no free virtual user when one was due; the threshold on dropped_iterations), the summary says how many.
//
//   STEADY_RATE (required)     iterations per second of the read and cart scenario
//   CHECKOUT_VUS (required)    virtual users of the checkout scenario; 0 runs no checkout (the reads beside the writes of
//                              infra/k8s writes, with a MIX of read kinds only)
//   STEADY_RESULT (/out/steady.json)   the file of the result
//   STEADY_SECONDS (300)       the length of the run
//   STEADY_VUS (100), STEADY_MAX_VUS (1000)   virtual users of the read scenario
//   CHECKOUT_THINK_SECONDS (0) a pause between two checkouts of one virtual user
import { sleep } from 'k6';
import { number } from './lib/config.js';
import { discover } from './lib/data.js';
import { browse, checkout } from './lib/flows.js';
import { baseOptions, expectBusinessStatuses, newContext } from './lib/http.js';
import { iterationsDone } from './lib/metrics.js';
import { counter, figures, reportOn, table } from './lib/summary.js';

const rate = number('STEADY_RATE');
const checkoutVus = number('CHECKOUT_VUS');
const seconds = number('STEADY_SECONDS', 300);
const think = number('CHECKOUT_THINK_SECONDS', 0);
const resultFile = __ENV.STEADY_RESULT || '/out/steady.json';

const FLOWS = ['home', 'category', 'product', 'search', 'search_filtered', 'cart_add', 'cart_read', 'cart_page', 'checkout_cart', 'checkout'];
const thresholds = {};
reportOn(thresholds, ['scenario:read_steady', 'scenario:checkout', 'kind:read', 'kind:cart', 'kind:checkout', ...FLOWS.map((flow) => `flow:${flow}`)]);
thresholds['dropped_iterations{scenario:read_steady}'] = ['count==0'];
thresholds['orders_placed{scenario:checkout}'] = [];
thresholds['payments_started{scenario:checkout}'] = [];
thresholds['iterations_done{scenario:checkout}'] = [];

export const options = {
  ...baseOptions,
  scenarios: {
    read_steady: {
      executor: 'constant-arrival-rate',
      rate,
      timeUnit: '1s',
      duration: `${seconds}s`,
      preAllocatedVUs: number('STEADY_VUS', 100),
      maxVUs: number('STEADY_MAX_VUS', 1000),
      exec: 'readSteady',
    },
    // k6 refuses a constant-vus scenario of 0 users.
    ...(checkoutVus > 0 ? { checkout: { executor: 'constant-vus', vus: checkoutVus, duration: `${seconds}s`, exec: 'checkoutLoop' } } : {}),
  },
  thresholds,
};

export function setup() {
  expectBusinessStatuses();
  return discover();
}

export function readSteady(data) {
  expectBusinessStatuses();
  browse(newContext(18), data);
}

export function checkoutLoop(data) {
  expectBusinessStatuses();
  checkout(newContext(19), data);
  iterationsDone.add(1);
  if (think > 0) {
    sleep(think);
  }
}

export function handleSummary(summary) {
  const result = {
    steady_iterations_per_second: rate,
    checkout_virtual_users: checkoutVus,
    seconds,
    read_and_cart: {
      scenario: figures(summary, 'scenario:read_steady', seconds),
      dropped_iterations: counter(summary, 'dropped_iterations', 'scenario:read_steady'),
      kinds: { read: figures(summary, 'kind:read', seconds), cart: figures(summary, 'kind:cart', seconds) },
    },
    checkout: {
      scenario: figures(summary, 'scenario:checkout', seconds),
      iterations: counter(summary, 'iterations_done', 'scenario:checkout'),
      orders_placed: counter(summary, 'orders_placed', 'scenario:checkout'),
      payments_started: counter(summary, 'payments_started', 'scenario:checkout'),
      flows: { checkout_cart: figures(summary, 'flow:checkout_cart', seconds), checkout: figures(summary, 'flow:checkout', seconds) },
    },
    flows: Object.fromEntries(FLOWS.filter((flow) => flow !== 'checkout_cart' && flow !== 'checkout').map((flow) => [flow, figures(summary, `flow:${flow}`, seconds)])),
  };
  // The same rule as the threshold on dropped_iterations: the verdict says why a run that fails is no measurement.
  result.measurement_at_rate = !(result.read_and_cart.dropped_iterations > 0);
  const text =
    table('Steady run: read and cart (maximum-throughput side)', [['scenario read_steady', result.read_and_cart.scenario], ['read', result.read_and_cart.kinds.read], ['cart', result.read_and_cart.kinds.cart], ...Object.entries(result.flows)]) +
    table(`Checkout at a limited concurrency of ${checkoutVus} (not a benchmark)`, [['scenario checkout', result.checkout.scenario], ['checkout_cart', result.checkout.flows.checkout_cart], ['checkout', result.checkout.flows.checkout]]) +
    `\norders placed ${result.checkout.orders_placed}, payments started ${result.checkout.payments_started}, dropped iterations of the read scenario ${result.read_and_cart.dropped_iterations}\n` +
    (result.measurement_at_rate ? 'verdict: a measurement at the rate\n' : `verdict: NOT a measurement at the rate: the generator dropped ${result.read_and_cart.dropped_iterations} iterations of the read scenario\n`);
  return { stdout: text, [resultFile]: JSON.stringify(result, null, 2) };
}
