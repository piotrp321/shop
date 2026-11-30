// The initial values of the writes scenario (docs/features/perf-writes/spec.md, R4 and D3): the sample of writes.js chosen as
// there and the state of every variant read from the database (the price and stock lists of the panel by product and the public
// offers), written to SNAPSHOT_FILE before the first write. writes.js with WRITE_SNAPSHOT writes to exactly these variants after
// it checked that they still have these values (R5), and its restore (WRITE_RESTORE) and writes-restore.js set them back. Writes
// nothing to the shop.
//
//   SNAPSHOT_FILE (required)           the file of the initial values (JSON), e.g. /w/initial.json
//   REFRESH_FILE                       when set, the newest refresh token of the session is written there for writes.js: the
//                                      token it started with expires 15 min after it was issued, the renewed session lives on.
//                                      Never in the snapshot, the output or the log. Nothing is written for the service account
//                                      (ADMIN_CLIENT_SECRET), which has no refresh token.
//   WRITE_RATE, WRITE_SAMPLE, WRITE_UNSTOCKED_SHARE, WRITE_PRICE_PROBES, WRITE_DISCOVER_PRODUCTS   as in writes.js
//   API_URL, API_HOST, KEYCLOAK_URL, KEYCLOAK_HOST, ADMIN_REFRESH_TOKEN or ADMIN_CLIENT_SECRET   lib/admin.js
//
// Exit code (k6): 0 the file written; 107 not (no or a refused token, not an administrator, the API not answering, an empty
// sample, a variant whose state cannot be read or changed while it was read). The session is not logged out: writes.js goes on
// with its newest refresh token (REFRESH_FILE).
import { PanelSession, SETUP_PARALLEL } from './lib/admin.js';
import { number, text } from './lib/env.js';
import { readStates } from './lib/restore.js';
import { snapshotOf, snapshotProblems } from './lib/restore-state.js';
import { requireAdministrator, sampleSettings, sampleVariants } from './lib/write-sample.js';

const settings = sampleSettings();
const rate = number('WRITE_RATE');
const snapshotFile = text('SNAPSHOT_FILE');
const refreshFile = __ENV.REFRESH_FILE || '';

export const options = {
  scenarios: { snapshot: { executor: 'per-vu-iterations', vus: 1, iterations: 1, maxDuration: '1m' } },
  setupTimeout: '15m',
  userAgent: 'shop-load-k6',
  // The reads of setup several at once (lib/admin.js, getJsonAll): the sample and the initial values of a thousand variants.
  batch: SETUP_PARALLEL,
  batchPerHost: SETUP_PARALLEL,
};

export function setup() {
  const started = Date.now();
  const session = new PanelSession();
  requireAdministrator(session);
  const { variants } = sampleVariants(session, settings, rate);
  if (variants.length === 0) {
    throw new Error('the sample is empty: no variant of the products read fits the scenario (raise WRITE_DISCOVER_PRODUCTS)');
  }
  const states = readStates(session, variants);
  const problems = [];
  const withInitial = variants.map((variant) => {
    const state = states.get(variant.variantId);
    if (state.error) {
      problems.push(`variant ${variant.variantId}: ${state.error}`);
    } else if (state.gross !== variant.initialPrice || state.purchasable !== variant.purchasable || state.reserved > 0) {
      problems.push(`variant ${variant.variantId}: changed while the sample was chosen`);
    }
    return { ...variant, initial: state.error ? null : state };
  });
  if (problems.length > 0) {
    throw new Error(`the initial values cannot be taken, run it again: ${problems.join('; ')}`);
  }
  const runId = `writes-${Date.now().toString(36)}-${Math.floor(Math.random() * 1e6).toString(36)}`;
  const snapshot = snapshotOf(runId, withInitial);
  const invalid = snapshotProblems(snapshot, variants.length);
  if (invalid.length > 0) {
    throw new Error(`the initial values are not complete: ${invalid.join('; ')}`);
  }
  console.log(`snapshot: ${variants.length} variants of the run ${runId} in ${((Date.now() - started) / 1000).toFixed(1)} s`);
  // Only handleSummary sees the setup data: the token goes to REFRESH_FILE there and is cut from the snapshot.
  return { snapshot, refresh: session.refreshToken };
}

export default function () {}

export function handleSummary(summary) {
  const snapshot = summary.setup_data && summary.setup_data.snapshot;
  if (!snapshot || !Array.isArray(snapshot.variants)) {
    return { stdout: '\nSnapshot: NOT written (the setup failed, the reason is above)\n' };
  }
  return {
    stdout: `\nSnapshot: ${snapshot.variants.length} variants of the run ${snapshot.runId} written to ${snapshotFile}\n`,
    [snapshotFile]: JSON.stringify(snapshot, null, 2),
    ...(refreshFile && summary.setup_data.refresh ? { [refreshFile]: summary.setup_data.refresh } : {}),
  };
}
