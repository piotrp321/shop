// The writes scenario (docs/features/search/spec.md, "Weryfikacja wydajności (PERF-2 etap B)"; criterion 3 of PERF-2 in
// docs/features/performance-program/plan.md): price changes and stock receipts through the API of the panel at a given rate
// (open model) on a sample of variants chosen at the start, the freshness of the index (W16: the time from the answer of a write
// to the moment the variant query sees it) and, after the writes, the consistency of the index with the confirmed writes (W13).
// Run by load/writes.sh (load/README.md, "Scenariusz zapisów"). The effects stay unless WRITE_RESTORE sets the variants back to
// their initial values (docs/features/perf-writes/spec.md, Z2 on the demo server).
//
// One virtual user drives everything with asynchronous requests, so the state of every variant (its version, the prices and the
// availability it may have) is in one place: the open model sends a write every 1/WRITE_RATE s whatever the answers, up to
// WRITE_MAX_IN_FLIGHT at once (a write that cannot start is dropped and counted); the price probes and the availability probes run
// next to it; the consistency check follows when every write has its answer.
//
//   WRITE_RATE (required)              writes per second of the open model (price changes and receipts of the bulk)
//   WRITE_SECONDS (60)                 how long the writes go on
//   WRITE_SAMPLE (40)                  variants in the sample
//   WRITE_UNSTOCKED_SHARE (0.1)        the share of the sample without available stock at the start (0 to 1)
//   WRITE_PRICE_PROBES (3)             purchasable variants of the sample that measure the freshness of the price
//   WRITE_PRICE_SHARE (0.5)            the share of price changes among the writes of the open model (0 to 1)
//   WRITE_MAX_IN_FLIGHT (100)          writes of the open model waiting for an answer at once
//   WRITE_DISCOVER_PRODUCTS (3 x WRITE_SAMPLE, at least 60)  products read to find the sample, from each source
//   FRESHNESS_POLL_MS (250)            the pause between two variant queries of a probe
//   FRESHNESS_TIMEOUT_SECONDS (120)    a change not seen this long is a timeout of its probe, which then stops
//   CHECK_TIMEOUT_SECONDS (120)        how long the consistency check may wait for the index to show the expected states
//   CHECK_POLL_SECONDS (2)             the pause between two rounds of the check
//   WRITE_TIMEOUT_SECONDS (60)         a write without an answer this long is unanswered (it may have been saved or not)
//   WRITE_SEND_TOLERANCE_MS (1000)     the error threshold of the generator: a write of the open model later than this is late
//   WRITE_STALL_TOLERANCE_MS (100)     the stall of the open model that keeps the rate (lib/write-state.js, stallTolerance)
//   WRITES_RESULT                     the file of the result (JSON), e.g. /out/writes.json
//   WRITE_SNAPSHOT                    the initial values of writes-snapshot.js (e.g. /w/initial.json): the sample is theirs, and the
//                                     run writes nothing unless every variant still has them (docs/features/perf-writes/spec.md, R5)
//   WRITE_RESTORE (0)                 1: after the check, set every variant back to the initial values of WRITE_SNAPSHOT and check the
//                                     database and the index (R6, R8; lib/restore.js), the result in RESTORE_RESULT
//   RESTORE_RESULT                    the file of the result of the restore (JSON), e.g. /out/restore.json
//   WRITE_LOGOUT (0)                  1: log the panel session out at the end (R3); not for a token copied from a browser, whose
//                                     session it would end
//   API_URL, API_HOST, KEYCLOAK_URL, KEYCLOAK_HOST, ADMIN_REFRESH_TOKEN   lib/admin.js
//
// Exit code (k6): 0 a measurement at the rate whose check passed; 99 no such measurement (lib/write-state.js, runVerdict: a write
// not sent at the rate: dropped, later than the error threshold of the generator, a window of 1 s outside the band of the rate or
// a catch-up write later than the stall tolerance; without an answer or with a 5xx; a change not seen within the freshness timeout;
// a refused write; a mismatch of the index; an error of the run such as a variant query beyond the window or through a cache or a
// token that cannot be renewed; a consistency check that did not finish); 107 the run could not start (no or a refused token, the
// API or Keycloak not answering, an empty sample, settings out of range); 105 interrupted. Every case says why, and the result has
// the verdict with its reasons. With WRITE_RESTORE the restore runs also after a failed run, and a restore that is not complete
// (restore_passed) is 99 too; the variants left and why are in the log and RESTORE_RESULT, and writes-restore.js resumes it.
import http from 'k6/http';
import { Counter, Gauge, Trend } from 'k6/metrics';
import { PanelSession, SETUP_PARALLEL, apiParams, apiUrl, logout } from './lib/admin.js';
import { number, text } from './lib/env.js';
import { loadSnapshot, readStates, recordRestore, restoreAndCheck, restoreBudgetSeconds, restorePending, restoreResult } from './lib/restore.js';
import { differences } from './lib/restore-state.js';
import { find } from './lib/variant-query.js';
import { INDEX_DIFFERS, requireAdministrator, sampleSettings, sampleVariants, share } from './lib/write-sample.js';
import {
  afterPriceChange,
  afterReceipt,
  allowedPrices,
  expectedStates,
  matchesIndex,
  catchUpStats,
  isCatchUp,
  isLate,
  lagBucket,
  rateBand,
  nextPrice,
  runVerdict,
  sendTolerance,
  stallTolerance,
  windowStats,
  startRecord,
  settleAll,
  writeOutcome,
} from './lib/write-state.js';

const settings = {
  rate: number('WRITE_RATE'),
  seconds: number('WRITE_SECONDS', 60),
  ...sampleSettings(),
  priceShare: share('WRITE_PRICE_SHARE', 0.5),
  maxInFlight: Math.max(1, Math.floor(number('WRITE_MAX_IN_FLIGHT', 100))),
  pollMs: number('FRESHNESS_POLL_MS', 250),
  freshnessTimeoutSeconds: number('FRESHNESS_TIMEOUT_SECONDS', 120),
  checkTimeoutSeconds: number('CHECK_TIMEOUT_SECONDS', 120),
  checkPollSeconds: number('CHECK_POLL_SECONDS', 2),
  writeTimeoutSeconds: Math.max(1, number('WRITE_TIMEOUT_SECONDS', 60)),
};
const toleranceSetting = text('WRITE_SEND_TOLERANCE_MS', '');
settings.sendToleranceMs = settings.rate > 0 ? sendTolerance(toleranceSetting === '' ? undefined : number('WRITE_SEND_TOLERANCE_MS')) : null;
const tolerance = settings.sendToleranceMs;
const stallSetting = text('WRITE_STALL_TOLERANCE_MS', '');
settings.stallToleranceMs = stallTolerance(stallSetting === '' ? undefined : number('WRITE_STALL_TOLERANCE_MS'));
const resultFile = text('WRITES_RESULT', '');
const flag = (name) => {
  const value = text(name, '0');
  if (value !== '0' && value !== '1') {
    throw new Error(`${name} must be 0 or 1, got '${value}'`);
  }
  return value === '1';
};
const snapshotFile = text('WRITE_SNAPSHOT', '');
// Read in the init context (open): a file that is missing or not complete stops the run before it starts.
const snapshot = snapshotFile === '' ? null : loadSnapshot(snapshotFile);
settings.restore = flag('WRITE_RESTORE');
settings.logout = flag('WRITE_LOGOUT');
if (settings.restore && snapshot === null) {
  throw new Error('WRITE_RESTORE=1 needs WRITE_SNAPSHOT: the initial values to restore');
}
const restoreFile = text('RESTORE_RESULT', '');

const sent = new Counter('writes_sent');
const changes = new Counter('changes_made');
const refused = new Counter('writes_refused');
const unanswered = new Counter('writes_unanswered');
const dropped = new Counter('writes_dropped');
const late = new Counter('writes_late');
const sendLag = new Trend('send_lag', true);
const lagBuckets = new Counter('send_lag_bucket');
// The proof of the rate, set at the end of the writes (lib/write-state.js, windowStats and catchUpStats).
const rateWindows = new Gauge('rate_windows');
const rateWindowMin = new Gauge('rate_window_min');
const rateWindowP5 = new Gauge('rate_window_p5');
const rateWindowP50 = new Gauge('rate_window_p50');
const rateWindowP95 = new Gauge('rate_window_p95');
const rateWindowMax = new Gauge('rate_window_max');
const rateWindowsBelow = new Gauge('rate_windows_below');
const rateWindowsAbove = new Gauge('rate_windows_above');
const rateWindowsOutside = new Gauge('rate_windows_outside');
const rateMean = new Gauge('rate_mean');
const catchUpWrites = new Gauge('catch_up_writes');
const catchUpMax = new Gauge('catch_up_max_in_window');
const LAG_BUCKET_NAMES = ['le_1', 'le_5', 'le_20', 'le_100', 'le_1000', 'gt_1000'];
const freshnessPrice = new Trend('freshness_price', true);
const freshnessAvailability = new Trend('freshness_availability', true);
const freshnessTimeouts = new Counter('freshness_timeouts');
const mismatches = new Counter('consistency_mismatches');
const uncertainVariants = new Gauge('consistency_uncertain_variants');
const consistencySeconds = new Gauge('consistency_seconds');
const runErrors = new Counter('run_errors');
const queryErrors = new Counter('query_errors');
const finished = new Gauge('run_finished');
const writeSeconds = new Gauge('write_phase_seconds');
// The window of the writes in ms since the epoch, from the first write to the last answer: the reads beside them are split by it.
const windowStart = new Gauge('writes_window_start_ms');
const windowEnd = new Gauge('writes_window_end_ms');
// The end of the check and of the restore after the writes: the reads beside them are quiet only after it (writes.sh).
const windowRestored = new Gauge('writes_window_restored_ms');

// The writes, the check and the restore finish within this; the setup reads a bounded number of products.
const maxSeconds =
  settings.seconds +
  settings.freshnessTimeoutSeconds +
  settings.writeTimeoutSeconds +
  settings.checkTimeoutSeconds +
  300 +
  (settings.restore ? restoreBudgetSeconds(snapshot.variants.length, settings.checkTimeoutSeconds) : 0);

export const options = {
  scenarios: { writes: { executor: 'per-vu-iterations', vus: 1, iterations: 1, maxDuration: `${maxSeconds}s` } },
  setupTimeout: '10m',
  userAgent: 'shop-load-k6',
  // The reads of setup several at once (lib/admin.js, getJsonAll): the sample and the initial values of a thousand variants.
  batch: SETUP_PARALLEL,
  batchPerHost: SETUP_PARALLEL,
  summaryTrendStats: ['avg', 'min', 'med', 'p(90)', 'p(95)', 'p(99)', 'p(99.9)', 'max', 'count'],
  // The counts of runVerdict (lib/write-state.js): any of them fails the run. run_finished is 0 from the start of the iteration and 1
  // only after the consistency check, so a check cut off by maxDuration fails too.
  thresholds: {
    writes_dropped: ['count==0'],
    writes_late: ['count==0'],
    rate_windows_outside: ['value==0'],
    catch_up_writes: ['value==0'],
    writes_unanswered: ['count==0'],
    freshness_timeouts: ['count==0'],
    writes_refused: ['count==0'],
    consistency_mismatches: ['count==0'],
    run_errors: ['count==0'],
    run_finished: ['value==1'],
    // Reported apart (no limit).
    'changes_made{action:price}': [],
    'changes_made{action:receipt}': [],
    'consistency_mismatches{kind:price}': [],
    'consistency_mismatches{kind:availability}': [],
    'freshness_timeouts{kind:price}': [],
    'freshness_timeouts{kind:availability}': [],
    'http_req_duration{name:price_change}': [],
    'http_req_duration{name:receipt}': [],
    'http_req_duration{name:variant_query}': [],
    'token_renewals{kind:background}': [],
    'token_renewals{kind:blocking}': [],
    ...Object.fromEntries(LAG_BUCKET_NAMES.map((bucket) => [`send_lag_bucket{bucket:${bucket}}`, []])),
    ...(settings.restore ? { restore_passed: ['value==1'] } : {}),
  },
};

// The variants of the snapshot as the sample, after the check that each still has its initial values (R5): anything else stops the
// run before its first write.
function snapshotSample(session) {
  const states = readStates(session, snapshot.variants);
  const problems = [];
  const variants = snapshot.variants.map((variant) => {
    const state = states.get(variant.variantId);
    if (state.error) {
      problems.push(`variant ${variant.variantId}: ${state.error}`);
      return null;
    }
    const changed = differences(variant.initial, state);
    if (changed.length > 0) {
      problems.push(`variant ${variant.variantId}: ${changed.join(', ')} differ from the initial values`);
    }
    return { ...variant, initialPrice: variant.initial.gross, purchasable: variant.initial.purchasable, priceVersion: state.priceVersion };
  });
  if (problems.length > 0) {
    throw new Error(`the sample no longer has its initial values, nothing written (take them again): ${problems.join('; ')}`);
  }
  console.log(`setup: the ${variants.length} variants of ${snapshotFile} (run ${snapshot.runId}) have their initial values`);
  return variants;
}

export function setup() {
  const session = new PanelSession();
  requireAdministrator(session);
  if (snapshot !== null) {
    return { runId: snapshot.runId, variants: snapshotSample(session), skipped: {} };
  }
  const { variants, skipped } = sampleVariants(session, settings, settings.rate);
  return { runId: `writes-${Date.now().toString(36)}-${Math.floor(Math.random() * 1e6).toString(36)}`, variants, skipped };
}

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, Math.max(0, ms)));

function problemOf(res) {
  try {
    const body = res.json() || {};
    return `${body.type || ''} ${body.detail || ''}`.trim();
  } catch (e) {
    return '';
  }
}

// The run of one virtual user: the records of the variants, the writes, the probes and the check.
class Run {
  constructor(data) {
    this.data = data;
    this.session = new PanelSession();
    this.records = new Map(data.variants.map((variant) => [variant.variantId, startRecord(variant.initialPrice, variant.purchasable)]));
    this.versions = new Map(data.variants.map((variant) => [variant.variantId, variant.priceVersion]));
    this.busy = new Set();
    this.keys = 0;
    this.refusals = 0;
    this.stopped = null;
    this.endAt = 0;
    this.start = 0;
    // The writes of the open model sent and caught up in every window of 1 s from the start, and all of them.
    this.sentPerWindow = [];
    this.catchUpsPerWindow = [];
    this.openSent = 0;
  }

  stop(reason) {
    if (this.stopped === null) {
      this.stopped = reason;
      runErrors.add(1, { kind: 'stopped' });
      console.error(`writes stopped: ${reason}`);
    }
  }

  // The Authorization header, or null when the token cannot be renewed (then the writes stop).
  async authorization() {
    try {
      return await this.session.authorization();
    } catch (error) {
      this.stop(error.message);
      return null;
    }
  }

  outcome(res, action, part) {
    const outcome = writeOutcome(res.status);
    if (outcome === 'confirmed') {
      changes.add(1, { action });
    } else if (outcome === 'refused') {
      refused.add(1, { action, status: String(res.status) });
      this.refusals += 1;
      if (this.refusals <= 10) {
        console.error(`refused ${action} (${part}): ${res.status} ${problemOf(res)}`);
      }
    } else {
      unanswered.add(1, { action });
    }
    return outcome;
  }

  // A write of the open model leaves now: its lag behind the time it was due (`due`, ms) goes to send_lag, and a lag above the
  // tolerance (lib/write-state.js, sendTolerance) counts it late. The probes have no due time.
  sending(due) {
    if (due === undefined) {
      return;
    }
    const now = Date.now();
    sendLag.add(now - due);
    lagBuckets.add(1, { bucket: lagBucket(now - due) });
    if (isLate(due, now, tolerance)) {
      late.add(1);
    }
    const second = Math.floor((now - this.start) / 1000);
    this.sentPerWindow[second] = (this.sentPerWindow[second] || 0) + 1;
    this.openSent += 1;
    if (isCatchUp(due, now, settings.rate, settings.stallToleranceMs)) {
      this.catchUpsPerWindow[second] = (this.catchUpsPerWindow[second] || 0) + 1;
    }
  }

  // The proof of the rate: the full windows of 1 s of WRITE_SECONDS (a write held back past the end is a catch-up of its window).
  rateFigures() {
    const full = Array.from({ length: Math.floor(settings.seconds) }, (_, i) => this.sentPerWindow[i] || 0);
    const stats = settings.rate > 0 ? windowStats(full, settings.rate, settings.stallToleranceMs) : windowStats([], 1, settings.stallToleranceMs);
    const catchUp = catchUpStats(Array.from({ length: this.catchUpsPerWindow.length }, (_, i) => this.catchUpsPerWindow[i] || 0));
    rateWindows.add(stats.windows);
    for (const [gauge, value] of [[rateWindowMin, stats.min], [rateWindowP5, stats.p5], [rateWindowP50, stats.p50], [rateWindowP95, stats.p95], [rateWindowMax, stats.max]]) {
      if (value !== null) {
        gauge.add(value);
      }
    }
    rateWindowsBelow.add(stats.below);
    rateWindowsAbove.add(stats.above);
    rateWindowsOutside.add(stats.below + stats.above);
    rateMean.add(settings.seconds > 0 ? this.openSent / settings.seconds : 0);
    catchUpWrites.add(catchUp.writes);
    catchUpMax.add(catchUp.maxInWindow);
  }

  // The variant is busy from the call on (before any await), so no second price change of it starts before this one has its answer.
  async changePrice(variant, price, part, due) {
    const id = variant.variantId;
    this.busy.add(id);
    const authorization = await this.authorization();
    if (authorization === null) {
      this.busy.delete(id);
      return null;
    }
    this.sending(due);
    sent.add(1, { action: 'price', part });
    const body = JSON.stringify({ gross: price, version: this.versions.get(id) });
    const res = await http.asyncRequest(
      'PUT',
      `${apiUrl}/api/v1/admin/variants/${id}/price`,
      body,
      apiParams('price_change', { Authorization: authorization, 'Content-Type': 'application/json' }, settings.writeTimeoutSeconds),
    );
    const at = Date.now();
    const outcome = this.outcome(res, 'price', part);
    this.records.set(id, afterPriceChange(this.records.get(id), price, outcome));
    if (outcome === 'confirmed') {
      this.versions.set(id, res.json('version'));
    }
    this.busy.delete(id);
    return { outcome, at };
  }

  async receive(variant, part, due) {
    const authorization = await this.authorization();
    if (authorization === null) {
      return null;
    }
    const id = variant.variantId;
    this.keys += 1;
    this.sending(due);
    sent.add(1, { action: 'receipt', part });
    const res = await http.asyncRequest(
      'POST',
      `${apiUrl}/api/v1/admin/variants/${id}/stock/receipts`,
      JSON.stringify({ quantity: 1, note: null }),
      apiParams('receipt', { Authorization: authorization, 'Content-Type': 'application/json', 'Idempotency-Key': `${this.data.runId}-${this.keys}` }, settings.writeTimeoutSeconds),
    );
    const at = Date.now();
    const outcome = this.outcome(res, 'receipt', part);
    this.records.set(id, afterReceipt(this.records.get(id), outcome));
    return { outcome, at };
  }

  // Waits until the variant query at the price finds the product; the freshness from `at` (the answer of the write) to the answer
  // of that query goes to the trend. False after the timeout or an error of the run.
  async seen(variant, price, at, trend, kind) {
    const limit = at + settings.freshnessTimeoutSeconds * 1000;
    while (Date.now() < limit) {
      const query = await find(variant, price);
      if (query.error) {
        queryErrors.add(1);
        if (query.cached) {
          this.stop(query.error);
          return false;
        }
      } else if (query.found) {
        trend.add(Date.now() - at);
        return true;
      } else if (query.beyondWindow) {
        runErrors.add(1, { kind: 'beyond_window' });
        console.error(`variant ${variant.variantId}: not found while the total ${query.total} is beyond the window`);
        return false;
      }
      await wait(settings.pollMs);
    }
    freshnessTimeouts.add(1, { kind });
    return false;
  }

  // A price probe: the next change of its variant starts only once the previous one is seen (the prices repeat).
  async priceProbe(variant) {
    while (Date.now() < this.endAt && this.stopped === null) {
      const record = this.records.get(variant.variantId);
      if (record.uncertain) {
        return;
      }
      const price = nextPrice(record.initialPrice, record.prices[0]);
      const write = await this.changePrice(variant, price, 'price_probe');
      if (write === null || write.outcome !== 'confirmed' || !(await this.seen(variant, price, write.at, freshnessPrice, 'price'))) {
        return;
      }
    }
  }

  // The availability probes: the first receipt of every variant without stock, spread evenly over the run, and the time until the
  // variant query at its price finds the product.
  async availabilityProbes(start) {
    const list = this.data.variants.filter((variant) => variant.part === 'unstocked');
    const pending = [];
    for (let i = 0; i < list.length; i += 1) {
      await wait(start + (i * settings.seconds * 1000) / list.length - Date.now());
      if (Date.now() >= this.endAt || this.stopped !== null) {
        break;
      }
      pending.push(
        this.receive(list[i], 'availability_probe').then((write) =>
          write !== null && write.outcome === 'confirmed' ? this.seen(list[i], list[i].initialPrice, write.at, freshnessAvailability, 'availability') : false,
        ),
      );
    }
    await Promise.all(pending);
  }

  // One write of the open model: a price change of a bulk variant without a write in flight, or a receipt of a purchasable one.
  write(due) {
    const usable = (variant) => !this.records.get(variant.variantId).uncertain;
    if (Math.random() < settings.priceShare) {
      const free = this.data.variants.filter((variant) => variant.part === 'bulk' && usable(variant) && !this.busy.has(variant.variantId));
      if (free.length === 0) {
        dropped.add(1, { reason: 'no_free_variant' });
        return Promise.resolve();
      }
      const variant = free[Math.floor(Math.random() * free.length)];
      const record = this.records.get(variant.variantId);
      return this.changePrice(variant, nextPrice(record.initialPrice, record.prices[0]), 'open', due);
    }
    const stocked = this.data.variants.filter((variant) => variant.part !== 'unstocked' && usable(variant));
    if (stocked.length === 0) {
      dropped.add(1, { reason: 'no_free_variant' });
      return Promise.resolve();
    }
    return this.receive(stocked[Math.floor(Math.random() * stocked.length)], 'open', due);
  }

  async openModel(start) {
    if (settings.rate <= 0) {
      return;
    }
    const inFlight = new Set();
    for (let i = 0; ; i += 1) {
      const due = start + (i * 1000) / settings.rate;
      if (due >= this.endAt || this.stopped !== null) {
        break;
      }
      await wait(due - Date.now());
      if (inFlight.size >= settings.maxInFlight) {
        dropped.add(1, { reason: 'in_flight' });
        continue;
      }
      const write = this.write(due).then(
        () => inFlight.delete(write),
        (error) => {
          inFlight.delete(write);
          this.stop(`a write failed: ${error.message}`);
        },
      );
      inFlight.add(write);
    }
    await Promise.all([...inFlight]);
  }

  // Whether the index shows one of the states the variant may have: the variant query at each of their prices.
  async evaluate(variant) {
    const states = expectedStates(this.records.get(variant.variantId));
    const foundAt = {};
    for (const price of [...new Set(states.map((state) => state.price))]) {
      const query = await find(variant, price);
      if (query.error) {
        queryErrors.add(1);
        return { ok: false, error: query.error };
      }
      if (query.beyondWindow) {
        return { ok: false, error: `not found at ${price} while the total ${query.total} is beyond the window` };
      }
      foundAt[price] = query.found;
      if (matchesIndex(states, foundAt)) {
        return { ok: true };
      }
    }
    return { ok: false };
  }

  // What the index shows: the prices (of the start and 1 grosz either side) at which the variant query finds the product.
  async shown(variant) {
    const found = [];
    for (const price of allowedPrices(variant.initialPrice)) {
      const query = await find(variant, price);
      if (query.error) {
        return `the query failed (${query.error})`;
      }
      if (query.found) {
        found.push(price);
      }
    }
    return found.length > 0 ? `purchasable at ${found.join(', ')}` : `not purchasable at ${allowedPrices(variant.initialPrice).join(', ')}`;
  }

  // The consistency check: the variant queries are repeated until every variant shows a state it may have (the queue of the
  // reindexing may lag), at most CHECK_TIMEOUT_SECONDS; then every variant left is a mismatch (or an error of the run).
  async check() {
    const started = Date.now();
    const deadline = started + settings.checkTimeoutSeconds * 1000;
    uncertainVariants.add(this.data.variants.filter((variant) => expectedStates(this.records.get(variant.variantId)).length > 1).length);
    let pending = this.data.variants;
    let last = new Map();
    while (true) {
      const still = [];
      last = new Map();
      for (let from = 0; from < pending.length; from += 8) {
        const batch = pending.slice(from, from + 8);
        const results = await Promise.all(batch.map((variant) => this.evaluate(variant)));
        batch.forEach((variant, i) => {
          if (!results[i].ok) {
            still.push(variant);
            last.set(variant.variantId, results[i]);
          }
        });
      }
      pending = still;
      if (pending.length === 0 || Date.now() >= deadline) {
        break;
      }
      await wait(settings.checkPollSeconds * 1000);
    }
    if (pending.length === 0) {
      consistencySeconds.add((Date.now() - started) / 1000);
    }
    for (const variant of pending) {
      const result = last.get(variant.variantId);
      if (result.error) {
        runErrors.add(1, { kind: 'check' });
        console.error(`consistency: variant ${variant.variantId} (product ${variant.productId}) cannot be checked: ${result.error}`);
        continue;
      }
      const kind = variant.part === 'unstocked' ? 'availability' : 'price';
      mismatches.add(1, { kind });
      const expected = expectedStates(this.records.get(variant.variantId))
        .map((state) => `${state.purchasable ? 'purchasable' : 'not purchasable'} at ${state.price}`)
        .join(' or ');
      console.error(
        `consistency: mismatch of variant ${variant.variantId} (product ${variant.productId}, ${variant.part}): expected ${expected}, the index shows ${await this.shown(variant)}`,
      );
    }
    console.log(`consistency: ${this.data.variants.length - pending.length} of ${this.data.variants.length} variants match the index`);
  }

  async go() {
    if ((await this.authorization()) === null) {
      return;
    }
    const start = Date.now();
    this.start = start;
    windowStart.add(start);
    this.endAt = start + settings.seconds * 1000;
    const probes = this.data.variants.filter((variant) => variant.part === 'price_probe');
    // A task that fails stops the others and is thrown only once every one of them ended: no write is in flight after go.
    try {
      await settleAll([this.openModel(start), this.availabilityProbes(start), ...probes.map((variant) => this.priceProbe(variant))], (error) =>
        this.stop(`a task of the run failed: ${error.message}`),
      );
    } finally {
      // Also after a failed task: the reads beside the writes are split by this window.
      windowEnd.add(Date.now());
    }
    // From the first write to the last answer (of a write or of a freshness query).
    writeSeconds.add((Date.now() - start) / 1000);
    this.rateFigures();
    await this.check();
    finished.add(1);
  }
}

export default async function (data) {
  // 0 until the check is done (threshold run_finished: a run cut off by maxDuration fails), the same for the restore.
  finished.add(0);
  if (settings.restore) {
    restorePending();
  }
  const run = new Run(data);
  try {
    await run.go();
  } finally {
    try {
      // Every write of the run has its answer here (go settles all its tasks, also after a failure), so the restore reads and
      // writes alone, synchronously.
      if (settings.restore) {
        recordRestore(restoreAndCheck(run.session, snapshot, settings.checkTimeoutSeconds, settings.checkPollSeconds).counts);
        windowRestored.add(Date.now());
      }
    } finally {
      if (settings.logout) {
        logout(run.session);
      }
    }
  }
}

const values = (summary, name) => (summary.metrics[name] ? summary.metrics[name].values : {});
const countOf = (summary, name) => values(summary, name).count || 0;
const round = (value) => (value === undefined || value === null ? null : Math.round(value));

function trendOf(summary, name) {
  const v = values(summary, name);
  return { count: v.count || 0, p50_ms: round(v.med), p95_ms: round(v['p(95)']), p99_ms: round(v['p(99)']), p99_9_ms: round(v['p(99.9)']), max_ms: round(v.max) };
}

// The value of a gauge, null when it was never set.
const gauge = (summary, name) => (values(summary, name).value === undefined ? null : values(summary, name).value);

// The result, also of an interrupted run: the sample (from setup) and the changes made so far.
export function handleSummary(summary) {
  const data = summary.setup_data || { variants: [], skipped: {} };
  const made = countOf(summary, 'changes_made');
  const result = {
    finished: values(summary, 'run_finished').value === 1,
    settings: { ...settings, apiUrl },
    sample: {
      size: data.variants.length,
      variants: data.variants.map((variant) => ({
        variantId: variant.variantId,
        productId: variant.productId,
        part: variant.part,
        initialPrice: variant.initialPrice,
        purchasableAtStart: variant.purchasable,
      })),
      left_out: data.skipped,
    },
    changes: {
      made,
      prices: countOf(summary, 'changes_made{action:price}'),
      receipts: countOf(summary, 'changes_made{action:receipt}'),
      // Over WRITE_SECONDS, the time the writes were sent; null when the run ended before (interrupted).
      per_second: values(summary, 'write_phase_seconds').value !== undefined && settings.seconds > 0 ? Number((made / settings.seconds).toFixed(2)) : null,
      write_phase_seconds: values(summary, 'write_phase_seconds').value === undefined ? null : Number(values(summary, 'write_phase_seconds').value.toFixed(1)),
      sent: countOf(summary, 'writes_sent'),
      refused: countOf(summary, 'writes_refused'),
      unanswered: countOf(summary, 'writes_unanswered'),
      dropped: countOf(summary, 'writes_dropped'),
      late: countOf(summary, 'writes_late'),
      send_lag: trendOf(summary, 'send_lag'),
      send_tolerance_ms: settings.sendToleranceMs,
      stall_tolerance_ms: settings.stallToleranceMs,
      // The proof of the rate of the open model (load/README.md, "Tempo"); null when the writes did not end (interrupted).
      rate: {
        planned_per_second: settings.rate,
        mean_sent_per_second: gauge(summary, 'rate_mean'),
        windows: {
          count: gauge(summary, 'rate_windows'),
          band: settings.rate > 0 ? rateBand(settings.rate, settings.stallToleranceMs) : null,
          min: gauge(summary, 'rate_window_min'),
          p5: gauge(summary, 'rate_window_p5'),
          p50: gauge(summary, 'rate_window_p50'),
          p95: gauge(summary, 'rate_window_p95'),
          max: gauge(summary, 'rate_window_max'),
          below: gauge(summary, 'rate_windows_below'),
          above: gauge(summary, 'rate_windows_above'),
        },
        catch_up: { writes: gauge(summary, 'catch_up_writes'), max_in_window: gauge(summary, 'catch_up_max_in_window') },
      },
      send_lag_histogram: Object.fromEntries(LAG_BUCKET_NAMES.map((bucket) => [bucket, countOf(summary, `send_lag_bucket{bucket:${bucket}}`)])),
      // Renewals of the access token during the run (a run longer than the life of a token, 300 s, has at least one).
      token_renewals: { background: countOf(summary, 'token_renewals{kind:background}'), blocking: countOf(summary, 'token_renewals{kind:blocking}') },
      duration: { price_change: trendOf(summary, 'http_req_duration{name:price_change}'), receipt: trendOf(summary, 'http_req_duration{name:receipt}') },
    },
    // null when the writes did not end (interrupted).
    window: { started_at_ms: gauge(summary, 'writes_window_start_ms'), ended_at_ms: gauge(summary, 'writes_window_end_ms'),
      restored_at_ms: gauge(summary, 'writes_window_restored_ms') },
    freshness: {
      price: trendOf(summary, 'freshness_price'),
      availability: trendOf(summary, 'freshness_availability'),
      timeouts: { price: countOf(summary, 'freshness_timeouts{kind:price}'), availability: countOf(summary, 'freshness_timeouts{kind:availability}') },
      // A change not seen within FRESHNESS_TIMEOUT_SECONDS is not in the percentiles, so with a timeout they are no result of W16.
      percentiles_valid: countOf(summary, 'freshness_timeouts') === 0,
    },
    consistency: {
      mismatches: countOf(summary, 'consistency_mismatches'),
      price: countOf(summary, 'consistency_mismatches{kind:price}'),
      availability: countOf(summary, 'consistency_mismatches{kind:availability}'),
      uncertain_variants: values(summary, 'consistency_uncertain_variants').value || 0,
      seconds_to_consistent: values(summary, 'consistency_seconds').value === undefined ? null : values(summary, 'consistency_seconds').value,
      run_errors: countOf(summary, 'run_errors'),
      query_errors: countOf(summary, 'query_errors'),
    },
  };
  const c = result.changes;
  const f = result.freshness;
  const k = result.consistency;
  // The same counts as the thresholds of the options: the verdict says why a run that fails is no measurement.
  result.verdict = runVerdict({
    finished: result.finished,
    dropped: c.dropped,
    late: c.late,
    windowsOutside: gauge(summary, 'rate_windows_outside'),
    catchUpWrites: gauge(summary, 'catch_up_writes'),
    unanswered: c.unanswered,
    freshnessTimeouts: f.timeouts.price + f.timeouts.availability,
    refused: c.refused,
    mismatches: k.mismatches,
    runErrors: k.run_errors,
  });
  const indexDiffered = (data.skipped || {})[INDEX_DIFFERS] || 0;
  const text =
    `\nWrites: ${result.finished ? 'finished' : 'NOT finished (interrupted or stopped before the end of the check)'}\n` +
    `verdict: ${result.verdict.passed ? 'a measurement at the rate, the index consistent' : `NO MEASUREMENT: ${result.verdict.reasons.join('; ')}`}\n` +
    (indexDiffered > 0 ? `WARNING: ${indexDiffered} candidates left out because the index differed from the offer at the start (W13; a previous run?)\n` : '') +
    `sample ${result.sample.size} variants; changes made ${c.made} (${c.prices} prices, ${c.receipts} receipts, ${c.per_second}/s), sent ${c.sent}, refused ${c.refused}, unanswered ${c.unanswered}, dropped ${c.dropped}, late ${c.late}\n` +
    `rate: planned ${c.rate.planned_per_second}/s, sent ${c.rate.mean_sent_per_second === null ? null : c.rate.mean_sent_per_second.toFixed(2)}/s on average; writes in the ${c.rate.windows.count} windows of 1 s: min ${c.rate.windows.min}, p5 ${c.rate.windows.p5}, p50 ${c.rate.windows.p50}, p95 ${c.rate.windows.p95}, max ${c.rate.windows.max}, ${c.rate.windows.below} below and ${c.rate.windows.above} above the band ${c.rate.windows.band ? `${c.rate.windows.band.low}-${c.rate.windows.band.high}` : '-'}; catch-up writes (later than the stall tolerance of ${c.stall_tolerance_ms} ms) ${c.rate.catch_up.writes}, at most ${c.rate.catch_up.max_in_window} in a window\n` +
    `send lag of the open model: p50 ${c.send_lag.p50_ms} ms, p95 ${c.send_lag.p95_ms} ms, p99 ${c.send_lag.p99_ms} ms, p99.9 ${c.send_lag.p99_9_ms} ms, max ${c.send_lag.max_ms} ms (error threshold of the generator ${c.send_tolerance_ms} ms); buckets ${LAG_BUCKET_NAMES.map((bucket) => `${bucket} ${c.send_lag_histogram[bucket]}`).join(', ')}\n` +
    `token renewals ${c.token_renewals.background} in the background, ${c.token_renewals.blocking} waited for\n` +
    `freshness${f.percentiles_valid ? '' : ' (NOT a result of W16: changes not seen within the timeout are left out)'}:\n` +
    `freshness of the price: ${f.price.count} samples, p50 ${f.price.p50_ms} ms, p95 ${f.price.p95_ms} ms, p99 ${f.price.p99_ms} ms, max ${f.price.max_ms} ms, timeouts ${f.timeouts.price}\n` +
    `freshness of the availability: ${f.availability.count} samples, p50 ${f.availability.p50_ms} ms, p95 ${f.availability.p95_ms} ms, max ${f.availability.max_ms} ms, timeouts ${f.timeouts.availability}\n` +
    `consistency: ${k.mismatches} mismatches (${k.price} price, ${k.availability} availability), ${k.uncertain_variants} variants checked against several states, consistent after ${k.seconds_to_consistent} s, run errors ${k.run_errors}\n` +
    `variants of the sample: ${result.sample.variants.map((variant) => variant.variantId).join(' ')}\n`;
  const out = { stdout: text };
  if (resultFile !== '') {
    out[resultFile] = JSON.stringify(result, null, 2);
  }
  if (settings.restore) {
    const restore = restoreResult(summary, snapshotFile, snapshot.runId);
    out.stdout += `restore: ${restore.verdict.passed ? 'every variant at its initial values in the database and the index' : `NOT COMPLETE: ${restore.verdict.reasons.join('; ')}; resume it with writes-restore.js and a new token`}\n`;
    if (restoreFile !== '') {
      out[restoreFile] = JSON.stringify(restore, null, 2);
    }
  }
  return out;
}
