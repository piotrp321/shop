// The logic of the index check after the orders of Z1 (docs/features/perf-writes/spec.md, R11; index-check.js): the ordered
// products from the lines the checkout logs (flows.js, LOG_ORDERED), what the variant query must show for a variant of the offer
// read from the database, and the verdict. Without k6 modules, so load/test/index-check-state.js runs it without a network.

// The products of the lines `<productId> <slug>`, every one once, in the order of its first line. A malformed line or a file without
// a product is an error: the check would otherwise pass on what it did not read.
export function orderedProducts(content) {
  const products = [];
  const seen = new Set();
  content.split('\n').forEach((raw, i) => {
    const line = raw.trim();
    if (line === '') {
      return;
    }
    const fields = line.split(/\s+/);
    if (fields.length !== 2) {
      throw new Error(`line ${i + 1} of the ordered products is not '<productId> <slug>': ${line.slice(0, 120)}`);
    }
    if (!seen.has(fields[0])) {
      seen.add(fields[0]);
      products.push({ productId: fields[0], slug: fields[1] });
    }
  });
  if (products.length === 0) {
    throw new Error('no ordered product to check');
  }
  return products;
}

// What the variant query (variant-query.js) must show for a variant: {price, found} — the product found at the price of its offer if
// and only if the variant is purchasable, the price the index gets (Cart GetProductOffers, also in a promotion) — or {skip: reason}
// for a variant the query cannot ask about.
export function expectation(axes, values, offer) {
  if (offer === undefined || offer === null) {
    return { skip: 'no offer' };
  }
  if (offer.gross === null || offer.gross === undefined) {
    return { skip: 'no price' };
  }
  if (axes.some((axis) => axis.includes(':'))) {
    return { skip: 'an axis with a colon' };
  }
  if (axes.length !== values.length) {
    return { skip: 'values do not match the axes' };
  }
  return { price: offer.gross, found: offer.purchasable === true };
}

// The verdict of the check: every variant agreeing or skipped with a reason; a mismatch, a variant that could not be checked (beyond
// the window of the results, an error of its query until the timeout) or an error of the run fails, as do counts that do not add up
// and a check of no variant. counts: products, variants, agreeing, skipped, mismatches, unchecked, errors.
export function indexCheckVerdict(counts) {
  const names = ['products', 'variants', 'agreeing', 'skipped', 'mismatches', 'unchecked', 'errors'];
  const reasons = names.filter((name) => typeof counts[name] !== 'number').map((name) => `the count ${name} is missing`);
  if (reasons.length > 0) {
    return { passed: false, reasons };
  }
  const rules = [
    ['mismatches', (n) => `${n} variants whose index differs from the offer in the database after the timeout`],
    ['unchecked', (n) => `${n} variants that could not be checked (beyond the window of the results or a query error until the timeout)`],
    ['errors', (n) => `${n} errors of the run`],
  ];
  for (const [name, reason] of rules) {
    if (counts[name] > 0) {
      reasons.push(reason(counts[name]));
    }
  }
  if (counts.agreeing === 0) {
    reasons.push('no variant agreeing: nothing was checked');
  }
  if (counts.agreeing + counts.skipped + counts.mismatches + counts.unchecked !== counts.variants) {
    reasons.push(`the counts do not add up to the ${counts.variants} variants`);
  }
  return { passed: reasons.length === 0, reasons };
}
