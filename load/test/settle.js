// The test of settleAll (load/lib/write-state.js; make load-logic, load/test/write-state.sh): the tasks of a run of writes.js are
// all ended before the restore starts, also when one of them failed early. No network; any failed check fails the run (exit 99).
import { check } from 'k6';
import { settleAll } from '../lib/write-state.js';

export const options = {
  scenarios: { logic: { executor: 'per-vu-iterations', vus: 1, iterations: 1, maxDuration: '30s' } },
  thresholds: { checks: ['rate==1'] },
};

const later = (ms, value) => new Promise((resolve) => setTimeout(() => resolve(value), ms));

export default async function () {
  // One task fails at once, another one still writes for 300 ms: settleAll ends only after it, with the first error.
  const events = [];
  const stops = [];
  let thrown = null;
  const failing = Promise.reject(new Error('first'));
  const slow = later(300).then(() => events.push('slow ended'));
  const alsoFailing = later(100).then(() => {
    throw new Error('second');
  });
  try {
    await settleAll([failing, slow, alsoFailing], (error) => stops.push(error.message));
  } catch (error) {
    thrown = error;
  }
  events.push('settled');
  check(null, {
    'a failure waits for the other tasks': () => events.join(',') === 'slow ended,settled',
    'the first error is thrown': () => thrown !== null && thrown.message === 'first',
    'the run is stopped once, at the first failure': () => stops.join(',') === 'first',
  });

  // No failure: settleAll ends after every task, without a stop.
  const done = [];
  let error = null;
  try {
    await settleAll([later(50).then(() => done.push(1)), later(10).then(() => done.push(2))], () => done.push('stop'));
  } catch (e) {
    error = e;
  }
  check(null, {
    'without a failure every task ended and nothing stopped': () => error === null && done.length === 2 && !done.includes('stop'),
  });
}
