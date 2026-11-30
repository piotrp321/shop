// The test of the initial values and the restore of the writes scenario (load/lib/restore-state.js; make load-logic,
// load/test/write-state.sh): the state of a variant read from the panel and the offers, the snapshot and its check, the
// differences from the initial values, the steps of the restore and the final check of the index. No network; any failed check
// fails the run (exit 99).
import { check } from 'k6';
import { differences, indexAgreement, restoreSteps, restoreVerdict, snapshotOf, snapshotProblems, variantState } from '../lib/restore-state.js';

export const options = {
  scenarios: { logic: { executor: 'per-vu-iterations', vus: 1, iterations: 1, maxDuration: '30s' } },
  thresholds: { checks: ['rate==1'] },
};

function verify(cases) {
  const safe = {};
  for (const [name, predicate] of Object.entries(cases)) {
    safe[name] = () => {
      try {
        return predicate() === true;
      } catch (error) {
        console.error(`${name}: ${error.message}`);
        return false;
      }
    };
  }
  check(null, safe);
}

const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

function throws(fn, fragment) {
  try {
    fn();
  } catch (error) {
    return String(error.message).includes(fragment);
  }
  return false;
}

const priceRow = (gross, version) => ({ variantId: 'v1', price: { gross, version, vatRateOutdated: false } });
const stockRow = (physical, reserved, version) => ({ variantId: 'v1', stock: { physical, reserved, available: physical - reserved, version } });
const state = (over) => ({ gross: 5000, priceVersion: 3, physical: 10, reserved: 2, stockVersion: 7, purchasable: true, ...over });
const variant = (id, over) => ({
  variantId: id,
  productId: `p-${id}`,
  categoryId: 'c1',
  options: [['Kolor', 'zielony']],
  part: 'bulk',
  initial: state(),
  ...over,
});

function states() {
  verify({
    'the state joins the price, the stock and the offer': () =>
      same(variantState(priceRow(5000, 3), stockRow(10, 2, 7), { purchasable: true }), state()),
    'a variant without a stock record has 0 units and no stock version': () =>
      same(variantState(priceRow(5000, 3), { variantId: 'v1', stock: null }, { purchasable: false }), state({ physical: 0, reserved: 0, stockVersion: null, purchasable: false })),
    'a variant without a price cannot be restored': () => throws(() => variantState({ variantId: 'v1', price: null }, stockRow(1, 0, 1), { purchasable: false }), 'no price'),
    'a price of an outdated VAT rate cannot be restored': () =>
      throws(() => variantState({ variantId: 'v1', price: { gross: 1, version: 1, vatRateOutdated: true } }, stockRow(1, 0, 1), { purchasable: true }), 'VAT'),
    'a variant missing from the price list is an error': () => throws(() => variantState(undefined, stockRow(1, 0, 1), { purchasable: true }), 'price list'),
    'a variant missing from the stock list is an error': () => throws(() => variantState(priceRow(1, 1), undefined, { purchasable: true }), 'stock list'),
    'a variant without an offer is an error': () => throws(() => variantState(priceRow(1, 1), stockRow(1, 0, 1), undefined), 'offer'),
  });
}

function snapshots() {
  const good = snapshotOf('run-1', [variant('a'), variant('b', { part: 'unstocked', initial: state({ physical: 0, reserved: 0, stockVersion: null, purchasable: false }) })]);
  verify({
    'the snapshot keeps the run and every variant with its initial state': () =>
      good.runId === 'run-1' && good.variants.length === 2 && good.variants[1].initial.stockVersion === null && typeof good.takenAt === 'string',
    'a complete snapshot has no problems': () => same(snapshotProblems(good, 2), []),
    'a snapshot of another number of variants is wrong': () => snapshotProblems(good, 3).some((p) => p.includes('3 variants expected')),
    'an empty snapshot is wrong': () => snapshotProblems(snapshotOf('run-1', []), 0).some((p) => p.includes('no variant')),
    'a snapshot that is not an object is wrong': () => [null, 'x', 1, []].every((value) => snapshotProblems(value).length > 0),
    'a snapshot without the run is wrong': () => snapshotProblems({ ...good, runId: '' }).some((p) => p.includes('runId')),
    'a variant twice is wrong': () => snapshotProblems(snapshotOf('r', [variant('a'), variant('a')])).some((p) => p.includes('twice')),
    'a missing initial field is wrong': () =>
      ['gross', 'priceVersion', 'physical', 'reserved', 'purchasable'].every((field) => {
        const initial = state();
        delete initial[field];
        return snapshotProblems(snapshotOf('r', [variant('a', { initial })])).some((p) => p.includes(field));
      }),
    'a field of a wrong type is wrong': () =>
      [{ gross: '5000' }, { gross: 0 }, { physical: -1 }, { reserved: 1.5 }, { purchasable: 'yes' }, { stockVersion: 'x' }].every(
        (over) => snapshotProblems(snapshotOf('r', [variant('a', { initial: state(over) })])).length > 0,
      ),
    'a variant without its identity is wrong': () =>
      ['variantId', 'productId', 'categoryId', 'options'].every((field) => {
        const v = variant('a');
        delete v[field];
        return snapshotProblems(snapshotOf('r', [v])).some((p) => p.includes(field));
      }),
  });
}

function diffs() {
  verify({
    'the same state has no differences': () => same(differences(state(), state()), []),
    'every changed value is named': () =>
      same(differences(state(), state({ gross: 5001, physical: 11, reserved: 3, purchasable: false })), ['price', 'physical', 'reserved', 'purchasable']),
    'a new version alone is no difference (the value is what is restored)': () => same(differences(state(), state({ priceVersion: 9, stockVersion: 12 })), []),
  });
}

function steps() {
  verify({
    'a variant at its initial values gets no write': () => same(restoreSteps(state(), state()), { steps: [], blocked: null }),
    'a changed price is set back with the current version': () =>
      same(restoreSteps(state(), state({ gross: 4999, priceVersion: 5 })).steps, [{ action: 'price', gross: 5000, version: 5 }]),
    'a changed physical stock is corrected to the initial units with the current stock version': () =>
      same(restoreSteps(state(), state({ physical: 14, stockVersion: 11 })).steps, [{ action: 'correction', physical: 10, version: 11 }]),
    'both change: the price and the correction': () =>
      same(
        restoreSteps(state(), state({ gross: 5001, priceVersion: 4, physical: 12, stockVersion: 9 })).steps.map((step) => step.action),
        ['price', 'correction'],
      ),
    'a variant without a stock record at the start is corrected to 0 units': () =>
      same(restoreSteps(state({ physical: 0, reserved: 0, stockVersion: null }), state({ physical: 3, reserved: 0, stockVersion: 2 })).steps, [{ action: 'correction', physical: 0, version: 2 }]),
    'more reserved now than the initial units: blocked, no write': () => {
      const result = restoreSteps(state({ physical: 1, reserved: 0 }), state({ physical: 4, reserved: 2 }));
      return result.steps.length === 0 && result.blocked.includes('reserved');
    },
    'a changed reservation alone cannot be restored by the scenario': () => {
      const result = restoreSteps(state(), state({ reserved: 3 }));
      return result.steps.length === 0 && result.blocked.includes('reserved');
    },
  });
}

function index() {
  verify({
    'a purchasable variant: found at its price, not 1 grosz either side': () =>
      indexAgreement(state(), { 4999: false, 5000: true, 5001: false }).ok === true,
    'a purchasable variant not found at its price disagrees': () => !indexAgreement(state(), { 4999: false, 5000: false, 5001: false }).ok,
    'a purchasable variant found at a neighbouring price disagrees (a changed price left in the index)': () =>
      [{ 4999: true, 5000: true, 5001: false }, { 4999: false, 5000: true, 5001: true }].every((found) => !indexAgreement(state(), found).ok),
    'a variant without stock: not found at any of the prices': () =>
      indexAgreement(state({ purchasable: false }), { 4999: false, 5000: false, 5001: false }).ok === true &&
      !indexAgreement(state({ purchasable: false }), { 4999: false, 5000: true, 5001: false }).ok,
    'a price not queried is no agreement': () => !indexAgreement(state(), { 5000: true, 5001: false }).ok,
    'the prices to query are the initial one and 1 grosz either side, within the limits': () =>
      same(indexAgreement(state({ gross: 1 }), { 1: true, 2: false }).prices, [1, 2]),
    'the problem names the price': () => indexAgreement(state(), { 4999: true, 5000: true, 5001: false }).problems.some((p) => p.includes('4999')),
  });
}

function verdicts() {
  const ok = { variants: 3, restored: 2, unchanged: 1, blocked: 0, failed: 0, databaseMismatches: 0, indexMismatches: 0, errors: 0 };
  verify({
    'every variant restored and both stores agree: passed': () => same(restoreVerdict(ok), { passed: true, reasons: [] }),
    'every count above 0 is a reason': () =>
      ['blocked', 'failed', 'databaseMismatches', 'indexMismatches', 'errors'].every((name) => {
        // A blocked or failed variant is one less restored, so the variants still add up.
        const moved = name === 'blocked' || name === 'failed' ? { restored: ok.restored - 1 } : {};
        const verdict = restoreVerdict({ ...ok, ...moved, [name]: 1 });
        return !verdict.passed && verdict.reasons.length === 1;
      }),
    'restored and unchanged not adding up to the variants is a reason': () => !restoreVerdict({ ...ok, unchanged: 0 }).passed,
    'a missing count fails': () => {
      const counts = { ...ok };
      delete counts.indexMismatches;
      return restoreVerdict(counts).reasons.some((reason) => reason.includes('indexMismatches'));
    },
  });
}

export default function () {
  states();
  snapshots();
  diffs();
  steps();
  index();
  verdicts();
}
