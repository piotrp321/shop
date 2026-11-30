// The initial values of the sample of the writes scenario and their restore (docs/features/perf-writes/spec.md, R4-R8), without
// I/O: the state of a variant as the database has it (the lists of the panel by product and the public offers), the snapshot
// written before the first write and its check, the differences from the initial values, the steps that set them back and the
// final check of the index. The I/O is in restore.js.
import { allowedPrices } from './write-state.js';

const isCount = (value) => Number.isInteger(value) && value >= 0;
const isVersion = (value) => Number.isInteger(value) && value >= 0;

// The state of a variant: the stored gross price and its version (GET /api/v1/admin/prices?productId=), the physical and reserved
// units and the stock version (GET /api/v1/admin/stock?productId=; a variant without a stock record has 0 of both and no version)
// and whether it is purchasable (GET /api/v1/product-offers). A variant missing from a list, without a price or with a price of
// an outdated VAT rate is an error: the scenario cannot set its price back.
export function variantState(priceVariant, stockVariant, offer) {
  if (priceVariant === undefined || priceVariant === null) {
    throw new Error('the variant is missing from the price list of its product');
  }
  if (stockVariant === undefined || stockVariant === null) {
    throw new Error('the variant is missing from the stock list of its product');
  }
  if (offer === undefined || offer === null) {
    throw new Error('the variant has no offer (the product is not published?)');
  }
  const price = priceVariant.price;
  if (price === null || price === undefined) {
    throw new Error('the variant has no price');
  }
  if (price.vatRateOutdated) {
    throw new Error('the price of the variant is of an outdated VAT rate');
  }
  const stock = stockVariant.stock;
  return {
    gross: price.gross,
    priceVersion: price.version,
    physical: stock ? stock.physical : 0,
    reserved: stock ? stock.reserved : 0,
    stockVersion: stock ? stock.version : null,
    purchasable: offer.purchasable === true,
  };
}

// The snapshot of a run: its id, when it was taken and every variant of the sample with what identifies it in the variant query
// (product, category, options), its part of the sample and its initial state.
export function snapshotOf(runId, variants) {
  return {
    runId,
    takenAt: new Date().toISOString(),
    variants: variants.map((variant) => ({
      variantId: variant.variantId,
      productId: variant.productId,
      categoryId: variant.categoryId,
      options: variant.options,
      part: variant.part,
      initial: variant.initial,
    })),
  };
}

function initialProblems(initial, where) {
  if (initial === null || typeof initial !== 'object' || Array.isArray(initial)) {
    return [`${where}: no initial state`];
  }
  const problems = [];
  if (!Number.isInteger(initial.gross) || initial.gross < 1) {
    problems.push(`${where}: gross is not a price in grosze`);
  }
  if (!isVersion(initial.priceVersion)) {
    problems.push(`${where}: priceVersion is not a version`);
  }
  for (const field of ['physical', 'reserved']) {
    if (!isCount(initial[field])) {
      problems.push(`${where}: ${field} is not a number of units`);
    }
  }
  if (initial.stockVersion !== null && !isVersion(initial.stockVersion)) {
    problems.push(`${where}: stockVersion is neither a version nor null`);
  }
  if (typeof initial.purchasable !== 'boolean') {
    problems.push(`${where}: purchasable is not true or false`);
  }
  return problems;
}

// What is wrong with a snapshot read back from its file: [] when it can be restored from. `expected`, when given, is the number of
// variants it must have.
export function snapshotProblems(snapshot, expected) {
  if (snapshot === null || typeof snapshot !== 'object' || Array.isArray(snapshot)) {
    return ['the snapshot is not an object'];
  }
  const problems = [];
  if (typeof snapshot.runId !== 'string' || snapshot.runId === '') {
    problems.push('the snapshot has no runId');
  }
  if (!Array.isArray(snapshot.variants) || snapshot.variants.length === 0) {
    return [...problems, 'the snapshot has no variant'];
  }
  if (expected !== undefined && snapshot.variants.length !== expected) {
    problems.push(`${expected} variants expected, the snapshot has ${snapshot.variants.length}`);
  }
  const seen = new Set();
  snapshot.variants.forEach((variant, i) => {
    const where = `variant ${i + 1}`;
    if (variant === null || typeof variant !== 'object') {
      problems.push(`${where}: not an object`);
      return;
    }
    for (const field of ['variantId', 'productId', 'categoryId']) {
      if (typeof variant[field] !== 'string' || variant[field] === '') {
        problems.push(`${where}: no ${field}`);
      }
    }
    if (!Array.isArray(variant.options) || !variant.options.every((pair) => Array.isArray(pair) && pair.length === 2)) {
      problems.push(`${where}: no options`);
    }
    if (seen.has(variant.variantId)) {
      problems.push(`${where}: the variant ${variant.variantId} is there twice`);
    }
    seen.add(variant.variantId);
    problems.push(...initialProblems(variant.initial, where));
  });
  return problems;
}

// The values of the current state that differ from the initial one: price, physical, reserved, purchasable. The versions are not
// compared: the restore sets the values back, the versions only grow.
export function differences(initial, current) {
  const out = [];
  if (initial.gross !== current.gross) {
    out.push('price');
  }
  for (const field of ['physical', 'reserved', 'purchasable']) {
    if (initial[field] !== current[field]) {
      out.push(field);
    }
  }
  return out;
}

// The writes that set the variant back to its initial values, with the current versions: the price (PUT …/price) and the physical
// units (a correction to the initial number). None when the values are the initial ones, so a restore can be repeated. The scenario
// does not change reservations, so a changed reservation blocks the restore of the variant, as does one larger than the initial
// units (a correction below what is reserved is refused).
export function restoreSteps(initial, current) {
  if (current.reserved !== initial.reserved) {
    return { steps: [], blocked: `reserved ${current.reserved} instead of ${initial.reserved}: changed outside the scenario (an order?)` };
  }
  if (current.reserved > initial.physical) {
    return { steps: [], blocked: `reserved ${current.reserved} exceeds the initial physical ${initial.physical}` };
  }
  const steps = [];
  if (current.gross !== initial.gross) {
    steps.push({ action: 'price', gross: initial.gross, version: current.priceVersion });
  }
  if (current.physical !== initial.physical) {
    steps.push({ action: 'correction', physical: initial.physical, version: current.stockVersion });
  }
  return { steps, blocked: null };
}

// Whether the index agrees with the initial state: the variant query at the initial price finds the product if and only if the
// variant is purchasable, and at 1 grosz either side it does not (a price of the run left in the index). foundAt: price -> whether
// the query found the product; a price not queried is a problem.
export function indexAgreement(initial, foundAt) {
  const prices = allowedPrices(initial.gross);
  const problems = [];
  for (const price of prices) {
    const expected = price === initial.gross ? initial.purchasable : false;
    if (!Object.prototype.hasOwnProperty.call(foundAt, price)) {
      problems.push(`not queried at ${price}`);
    } else if (foundAt[price] !== expected) {
      problems.push(`${foundAt[price] ? 'found' : 'not found'} at ${price}, expected ${expected ? 'found' : 'not found'}`);
    }
  }
  return { ok: problems.length === 0, problems, prices };
}

// The verdict of a restore: every variant restored or already at its initial values, none blocked or failed, the database and the
// index agreeing with the initial values everywhere and no error of the run. counts: variants, restored, unchanged, blocked, failed,
// databaseMismatches, indexMismatches, errors; a missing count fails.
export function restoreVerdict(counts) {
  const rules = [
    ['blocked', (n) => `${n} variants cannot be restored by the scenario (a reservation changed or an active promotion)`],
    ['failed', (n) => `${n} variants not restored (a write refused or without an answer after the retries)`],
    ['databaseMismatches', (n) => `${n} variants whose price, stock or availability in the database differ from the initial values`],
    ['indexMismatches', (n) => `${n} variants whose index differs from the initial values`],
    ['errors', (n) => `${n} errors of the run`],
  ];
  const reasons = [];
  for (const name of ['variants', 'restored', 'unchanged', ...rules.map(([rule]) => rule)]) {
    if (typeof counts[name] !== 'number') {
      reasons.push(`the count ${name} is missing`);
    }
  }
  if (reasons.length > 0) {
    return { passed: false, reasons };
  }
  for (const [name, reason] of rules) {
    if (counts[name] > 0) {
      reasons.push(reason(counts[name]));
    }
  }
  if (counts.restored + counts.unchanged + counts.blocked + counts.failed !== counts.variants) {
    reasons.push(`${counts.variants} variants, but ${counts.restored} restored, ${counts.unchanged} unchanged, ${counts.blocked} blocked and ${counts.failed} failed`);
  }
  return { passed: reasons.length === 0, reasons };
}
