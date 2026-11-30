// The reads and writes of the initial values and the restore of the writes scenario (docs/features/perf-writes/spec.md, R4-R8):
// the state of the variants from the database (the lists of the panel by product, which read by id, not through the index, and the
// public offers), the restore of every variant to its initial values and the final check of the database and the index. Used by
// writes-snapshot.js, writes.js (WRITE_SNAPSHOT, WRITE_RESTORE) and writes-restore.js; the logic is in restore-state.js.
// Synchronous requests (several at once by http.batch): it runs when no write of the run is in flight.
import { sleep } from 'k6';
import http from 'k6/http';
import { Gauge } from 'k6/metrics';
import { apiParams, apiUrl, getJsonAll } from './admin.js';
import { findSync } from './variant-query.js';
import { differences, indexAgreement, restoreSteps, restoreVerdict, snapshotProblems, variantState } from './restore-state.js';

const OFFERS_AT_ONCE = 48;
// The problem of a price change of a variant in an active promotion: 409 whatever the version (PriceLockedByPromotion::TYPE).
const PRICE_LOCKED = 'tag:piotrp321.github.io,2026:shop/problems/price-locked-by-promotion';
// The attempts of the restore of one variant: a 409 (the version changed in between), no answer or a 5xx read the state again.
const ATTEMPTS = 5;
const sleepMs = (ms) => sleep(ms / 1000);

// The offers of the products: productId -> variantId -> offer.
function offersOf(productIds) {
  const paths = [];
  for (let from = 0; from < productIds.length; from += OFFERS_AT_ONCE) {
    paths.push(`/api/v1/product-offers?${productIds.slice(from, from + OFFERS_AT_ONCE).map((id) => `productId=${id}`).join('&')}`);
  }
  const offers = {};
  for (const page of getJsonAll(paths)) {
    for (const product of page.items) {
      offers[product.productId] = Object.fromEntries(product.variants.map((variant) => [variant.variantId, variant]));
    }
  }
  return offers;
}

function variantsOfList(body) {
  return body.items.length > 0 ? Object.fromEntries(body.items[0].variants.map((variant) => [variant.variantId, variant])) : {};
}

// The current state of every variant: variantId -> state, or {error} for a variant whose state cannot be read (restore-state.js,
// variantState). An error of the API is thrown.
export function readStates(session, variants) {
  const productIds = [...new Set(variants.map((variant) => variant.productId))];
  const offers = offersOf(productIds);
  const prices = {};
  const stock = {};
  const lists = getJsonAll(productIds.flatMap((id) => [`/api/v1/admin/prices?productId=${id}`, `/api/v1/admin/stock?productId=${id}`]), session);
  productIds.forEach((id, i) => {
    prices[id] = variantsOfList(lists[2 * i]);
    stock[id] = variantsOfList(lists[2 * i + 1]);
  });
  const out = new Map();
  for (const variant of variants) {
    try {
      out.set(
        variant.variantId,
        variantState(prices[variant.productId][variant.variantId], stock[variant.productId][variant.variantId], (offers[variant.productId] || {})[variant.variantId]),
      );
    } catch (error) {
      out.set(variant.variantId, { error: error.message });
    }
  }
  return out;
}

function readState(session, variant) {
  try {
    return readStates(session, [variant]).get(variant.variantId);
  } catch (error) {
    return { error: error.message, transient: true };
  }
}

function problemType(res) {
  try {
    return (res.json() || {}).type || '';
  } catch (e) {
    return '';
  }
}

function send(session, variant, step, runId) {
  const headers = { Authorization: session.authorizationSync(), 'Content-Type': 'application/json' };
  if (step.action === 'price') {
    return http.put(`${apiUrl}/api/v1/admin/variants/${variant.variantId}/price`, JSON.stringify({ gross: step.gross, version: step.version }), apiParams('restore_price', headers));
  }
  const body = { physical: step.physical, version: step.version, reason: 'other', note: `Przywrócenie stanu po pomiarze ${runId}` };
  return http.post(`${apiUrl}/api/v1/admin/variants/${variant.variantId}/stock/corrections`, JSON.stringify(body), apiParams('restore_stock', headers));
}

// Sets one variant back to its initial values: {outcome: restored | unchanged | blocked | failed, detail}. The state is read before
// every write, so the restore can be repeated and resumed: a variant at its initial values gets no write.
export function restoreVariant(session, variant, runId) {
  let wrote = false;
  let last = '';
  // One read more than the attempts of writes: the last writes are confirmed by a read too.
  for (let attempt = 1; attempt <= ATTEMPTS + 1; attempt += 1) {
    const current = readState(session, variant);
    if (current.error) {
      last = current.error;
      if (!current.transient) {
        return { outcome: 'failed', detail: current.error };
      }
      sleepMs(1000 * attempt);
      continue;
    }
    const plan = restoreSteps(variant.initial, current);
    if (plan.blocked !== null) {
      return { outcome: 'blocked', detail: plan.blocked };
    }
    if (plan.steps.length === 0) {
      return { outcome: wrote ? 'restored' : 'unchanged', detail: '' };
    }
    if (attempt > ATTEMPTS) {
      last = `still differs: ${differences(variant.initial, current).join(', ')}`;
      break;
    }
    for (const step of plan.steps) {
      let res;
      try {
        res = send(session, variant, step, runId);
      } catch (error) {
        // The token cannot be renewed: no write can be sent any more.
        return { outcome: 'failed', detail: `${step.action} not sent: ${error.message}` };
      }
      if (res.status >= 200 && res.status < 300) {
        wrote = true;
        continue;
      }
      last = `${step.action} answered ${res.status}`;
      if (res.status === 409 && problemType(res) === PRICE_LOCKED) {
        return { outcome: 'blocked', detail: 'in an active promotion: the price can be set back only after it ends' };
      }
      if (res.status !== 409 && res.status >= 400 && res.status < 500) {
        return { outcome: 'failed', detail: `${last} ${problemType(res)}`.trim() };
      }
      // 409: the version changed; no answer or a 5xx: it may have been saved. Either way the state is read again.
      sleepMs(1000 * attempt);
      break;
    }
  }
  return { outcome: 'failed', detail: `not restored after ${ATTEMPTS} attempts (${last})` };
}

// The final check of one variant: the database (the values differing from the initial ones) and the index (restore-state.js,
// indexAgreement), or an error.
function checkVariant(session, variant) {
  const current = readState(session, variant);
  if (current.error) {
    return { error: current.error };
  }
  const foundAt = {};
  for (const price of indexAgreement(variant.initial, {}).prices) {
    const query = findSync(variant, price);
    if (query.error) {
      return { error: query.error };
    }
    if (query.beyondWindow) {
      return { error: `not found at ${price} while the total ${query.total} is beyond the window` };
    }
    foundAt[price] = query.found;
  }
  return { database: differences(variant.initial, current), index: indexAgreement(variant.initial, foundAt).problems };
}

// The final check of every variant, repeated until both stores agree or the timeout (the queue of the reindexing may lag):
// variantId -> {database: [], index: [], error}.
export function checkAll(session, variants, timeoutSeconds, pollSeconds) {
  const deadline = Date.now() + timeoutSeconds * 1000;
  const results = new Map();
  let pending = variants;
  while (true) {
    const still = [];
    for (const variant of pending) {
      const result = checkVariant(session, variant);
      results.set(variant.variantId, result);
      if (result.error || result.database.length > 0 || result.index.length > 0) {
        still.push(variant);
      }
    }
    pending = still;
    if (pending.length === 0 || Date.now() >= deadline) {
      return results;
    }
    sleepMs(pollSeconds * 1000);
  }
}

// The restore of the snapshot and its final check, with the counts of restore-state.js, restoreVerdict, and every variant that is
// not right logged with the reason.
export function restoreAndCheck(session, snapshot, timeoutSeconds, pollSeconds) {
  const counts = { variants: snapshot.variants.length, restored: 0, unchanged: 0, blocked: 0, failed: 0, databaseMismatches: 0, indexMismatches: 0, errors: 0 };
  const variants = [];
  for (const variant of snapshot.variants) {
    const result = restoreVariant(session, variant, snapshot.runId);
    counts[result.outcome] += 1;
    if (result.outcome === 'blocked' || result.outcome === 'failed') {
      console.error(`restore: variant ${variant.variantId} (product ${variant.productId}) ${result.outcome}: ${result.detail}`);
    }
    variants.push({ variantId: variant.variantId, productId: variant.productId, restore: result.outcome, detail: result.detail });
  }
  const checked = checkAll(session, snapshot.variants, timeoutSeconds, pollSeconds);
  for (const entry of variants) {
    const result = checked.get(entry.variantId);
    entry.check = result;
    if (result.error) {
      counts.errors += 1;
      console.error(`restore check: variant ${entry.variantId} cannot be checked: ${result.error}`);
      continue;
    }
    if (result.database.length > 0) {
      counts.databaseMismatches += 1;
      console.error(`restore check: variant ${entry.variantId} differs in the database: ${result.database.join(', ')}`);
    }
    if (result.index.length > 0) {
      counts.indexMismatches += 1;
      console.error(`restore check: variant ${entry.variantId} differs in the index: ${result.index.join('; ')}`);
    }
  }
  console.log(
    `restore: ${counts.restored} restored, ${counts.unchanged} already at the initial values, ${counts.blocked} blocked, ${counts.failed} failed; check: ${counts.databaseMismatches} database and ${counts.indexMismatches} index mismatches, ${counts.errors} errors`,
  );
  return { counts, variants };
}

// The snapshot of writes-snapshot.js read from its file in the init context (open), or an error that says what is wrong with it.
export function loadSnapshot(path) {
  let content;
  try {
    content = open(path);
  } catch (error) {
    throw new Error(`the initial values ${path} cannot be read: ${error.message}`);
  }
  let snapshot;
  try {
    snapshot = JSON.parse(content);
  } catch (error) {
    throw new Error(`the initial values ${path} are not JSON: ${error.message}`);
  }
  const problems = snapshotProblems(snapshot);
  if (problems.length > 0) {
    throw new Error(`the initial values ${path} cannot be restored from: ${problems.join('; ')}`);
  }
  return snapshot;
}

// The time the restore and its check may take at most: the final check plus the attempts of every variant (their pauses add up to
// 15 s) and its reads.
export function restoreBudgetSeconds(variants, checkTimeoutSeconds) {
  return checkTimeoutSeconds + 30 * variants;
}

// The counts of the restore (restore-state.js, restoreVerdict) as gauges, so handleSummary can write them; restore_passed is the
// verdict (a threshold of the scripts that restore).
const COUNTS = ['variants', 'restored', 'unchanged', 'blocked', 'failed', 'databaseMismatches', 'indexMismatches', 'errors'];
const metricOf = (name) => `restore_${name.replace(/[A-Z]/g, (c) => `_${c.toLowerCase()}`)}`;
const gauges = Object.fromEntries(COUNTS.map((name) => [name, new Gauge(metricOf(name))]));
const passed = new Gauge('restore_passed');

export function recordRestore(counts) {
  for (const name of COUNTS) {
    gauges[name].add(counts[name]);
  }
  passed.add(restoreVerdict(counts).passed ? 1 : 0);
}

// Restore not done (the run ended before): restore_passed 0 from the start, so a run cut off fails its threshold.
export function restorePending() {
  passed.add(0);
}

// The result of the restore from the summary of k6: the counts, the verdict and the snapshot it was restored from; null counts when
// the restore did not run to its end.
export function restoreResult(summary, snapshotPath, runId) {
  const metric = (name) => (summary.metrics[name] && summary.metrics[name].values.value !== undefined ? summary.metrics[name].values.value : undefined);
  const counts = Object.fromEntries(COUNTS.map((name) => [name, metric(metricOf(name))]));
  const ran = COUNTS.every((name) => counts[name] !== undefined);
  return {
    runId,
    snapshot: snapshotPath,
    finished: ran,
    counts: ran ? counts : null,
    verdict: ran ? restoreVerdict(counts) : { passed: false, reasons: ['the restore did not run to its end (interrupted, or the run stopped before it)'] },
  };
}
