// The restore of the writes scenario resumed from its initial values (docs/features/perf-writes/spec.md, R7): every variant of
// WRITE_SNAPSHOT (the file of writes-snapshot.js) set back to its initial price and physical units, then the final check of the
// database and the index (R8; lib/restore.js). A variant already at its initial values gets no write, so it can be run again
// after any failure, also of itself.
//
//   WRITE_SNAPSHOT (required)          the initial values, e.g. /w/initial.json
//   RESTORE_RESULT                     the file of the result (JSON), e.g. /out/restore.json
//   CHECK_TIMEOUT_SECONDS (120)        how long the final check may wait for the index to show the initial values
//   CHECK_POLL_SECONDS (2)             the pause between two rounds of the check
//   WRITE_LOGOUT (0)                   1: log the panel session out at the end
//   API_URL, API_HOST, KEYCLOAK_URL, KEYCLOAK_HOST, ADMIN_REFRESH_TOKEN   lib/admin.js
//
// Exit code (k6): 0 every variant at its initial values in both stores; 99 not (blocked, failed, a mismatch or an error: the
// variants and why are in the log and RESTORE_RESULT); 107 the run could not start (the file, the token, not an administrator).
import { PanelSession, logout } from './lib/admin.js';
import { number, text } from './lib/env.js';
import { loadSnapshot, recordRestore, restoreAndCheck, restoreBudgetSeconds, restorePending, restoreResult } from './lib/restore.js';
import { requireAdministrator } from './lib/write-sample.js';

const snapshotFile = text('WRITE_SNAPSHOT');
const resultFile = text('RESTORE_RESULT', '');
const checkTimeoutSeconds = number('CHECK_TIMEOUT_SECONDS', 120);
const checkPollSeconds = number('CHECK_POLL_SECONDS', 2);
const logoutAtEnd = text('WRITE_LOGOUT', '0');
if (logoutAtEnd !== '0' && logoutAtEnd !== '1') {
  throw new Error(`WRITE_LOGOUT must be 0 or 1, got '${logoutAtEnd}'`);
}
const snapshot = loadSnapshot(snapshotFile);

export const options = {
  scenarios: {
    restore: { executor: 'per-vu-iterations', vus: 1, iterations: 1, maxDuration: `${restoreBudgetSeconds(snapshot.variants.length, checkTimeoutSeconds) + 120}s` },
  },
  userAgent: 'shop-load-k6',
  thresholds: { restore_passed: ['value==1'] },
};

export function setup() {
  requireAdministrator(new PanelSession());
}

export default function () {
  restorePending();
  const session = new PanelSession();
  try {
    recordRestore(restoreAndCheck(session, snapshot, checkTimeoutSeconds, checkPollSeconds).counts);
  } finally {
    if (logoutAtEnd === '1') {
      logout(session);
    }
  }
}

export function handleSummary(summary) {
  const restore = restoreResult(summary, snapshotFile, snapshot.runId);
  const out = {
    stdout: `\nRestore of ${snapshot.runId}: ${restore.verdict.passed ? 'every variant at its initial values in the database and the index' : `NOT COMPLETE: ${restore.verdict.reasons.join('; ')}`}\n`,
  };
  if (resultFile !== '') {
    out[resultFile] = JSON.stringify(restore, null, 2);
  }
  return out;
}
