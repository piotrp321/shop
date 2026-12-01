// The sample of the writes scenario (writes.js, setup): variants with a price in published products, chosen at the start of the
// run. Purchasable ones come from random chunks of the sitemap (one variant per product), the ones without available stock also
// from the stock list of the panel (`level=out_of_stock`). A candidate enters the sample only when its price version is known,
// the index shows it as the offer does (the variant query at its price finds the product if and only if it is purchasable) and
// the query at every price it may get has its total in the window. The reads are bounded by WRITE_DISCOVER_PRODUCTS, not by the
// size of the catalog. The reads of products and of the candidates go several at once (getJsonAll, findAll), so a sample of a
// thousand variants fits the setupTimeout of the scripts.
import { getJson, getJsonAll } from './admin.js';
import { number } from './env.js';
import { findAll } from './variant-query.js';
import { RESULT_WINDOW, allowedPrices, chooseSample, ineligibility } from './write-state.js';

function share(name, fallback) {
  const value = number(name, fallback);
  if (value > 1) {
    throw new Error(`${name} must be between 0 and 1, got ${value}`);
  }
  return value;
}

// The settings of the sample (writes.js, header): WRITE_SAMPLE, WRITE_UNSTOCKED_SHARE, WRITE_PRICE_PROBES, WRITE_DISCOVER_PRODUCTS.
export function sampleSettings() {
  const size = Math.floor(number('WRITE_SAMPLE', 40));
  return {
    size,
    unstockedShare: share('WRITE_UNSTOCKED_SHARE', 0.1),
    priceProbes: Math.floor(number('WRITE_PRICE_PROBES', 3)),
    discoverProducts: Math.floor(number('WRITE_DISCOVER_PRODUCTS', Math.max(60, 3 * size))),
  };
}

export { share };

const OFFERS_AT_ONCE = 48;
const STOCK_PAGE = 100;
// The reason of a candidate whose index differs from its offer at the start: maybe a mismatch left by a previous run (W13).
export const INDEX_DIFFERS = 'the index differs from the offer at the start';

function shuffled(list) {
  const rest = [...list];
  const out = [];
  while (rest.length > 0) {
    out.push(rest.splice(Math.floor(Math.random() * rest.length), 1)[0]);
  }
  return out;
}

const count = (skipped, reason) => {
  skipped[reason] = (skipped[reason] || 0) + 1;
};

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

// The candidates of products {productId, categoryId, axes, variants: [{variantId, values}]}: the eligible variants, purchasable
// ones (one per product) and the ones without available stock (every one).
function candidatesOf(products, skipped) {
  const offers = offersOf(products.map((product) => product.productId));
  const stocked = [];
  const unstocked = [];
  for (const product of products) {
    const eligible = [];
    for (const variant of product.variants) {
      const offer = (offers[product.productId] || {})[variant.variantId];
      const reason = ineligibility(product.axes, variant.values, offer);
      if (reason !== null) {
        count(skipped, reason);
        continue;
      }
      eligible.push({
        variantId: variant.variantId,
        productId: product.productId,
        categoryId: product.categoryId,
        options: product.axes.map((axis, i) => [axis, variant.values[i]]),
        initialPrice: offer.gross,
        purchasable: offer.purchasable,
      });
    }
    const purchasable = eligible.filter((variant) => variant.purchasable);
    if (purchasable.length > 0) {
      stocked.push(purchasable[Math.floor(Math.random() * purchasable.length)]);
    }
    unstocked.push(...eligible.filter((variant) => !variant.purchasable));
  }
  return { stocked, unstocked };
}

// Published products from random chunks of the sitemap, up to `limit`.
function sitemapProducts(limit) {
  const slugs = [];
  for (const chunk of shuffled(getJson('/api/v1/sitemap/product-chunks').chunks)) {
    slugs.push(...shuffled(getJson(`/api/v1/sitemap/products?chunk=${encodeURIComponent(chunk.key)}`).items.map((item) => item.slug)));
    if (slugs.length >= limit) {
      break;
    }
  }
  const products = [];
  for (const details of getJsonAll(slugs.slice(0, limit).map((slug) => `/api/v1/products/${encodeURIComponent(slug)}`), null, true)) {
    if (details !== null && details.breadcrumb.length > 0) {
      products.push({
        productId: details.id,
        categoryId: details.breadcrumb[details.breadcrumb.length - 1].id,
        axes: details.variantAxes,
        variants: details.variants.map((variant) => ({ variantId: variant.variantId, values: variant.values })),
      });
    }
  }
  return products;
}

// Published products with a variant without available stock, from the stock list of the panel, up to `limit`.
function outOfStockProducts(session, limit) {
  const ids = [];
  let after = null;
  do {
    const page = getJson(`/api/v1/admin/stock?level=out_of_stock&perPage=${STOCK_PAGE}${after ? `&after=${encodeURIComponent(after)}` : ''}`, session);
    ids.push(...page.items.map((item) => item.productId));
    after = page.next;
  } while (after && ids.length < limit);
  const products = [];
  for (const product of getJsonAll(shuffled(ids).slice(0, limit).map((id) => `/api/v1/admin/products/${id}`), session, true)) {
    if (product !== null && product.status === 'published') {
      products.push({
        productId: product.id,
        categoryId: product.mainCategoryId,
        axes: product.variantAxes,
        variants: product.variants.map((variant) => ({ variantId: variant.variantId, values: variant.values })),
      });
    }
  }
  return products;
}

const firstList = (body) => (body.items.length > 0 ? body.items[0].variants : []);

// For each candidate (in order) whether it can be in the sample (its price version, the index at the start, the window at every
// price it may get): {checked} or {reason}. A run error (an error of the API or a cache) of a candidate that passed the steps before
// it is thrown, as when the candidates are checked one by one.
function verifyAll(candidates, session) {
  const lists = getJsonAll(
    candidates.flatMap((candidate) => [`/api/v1/admin/prices?productId=${candidate.productId}`, `/api/v1/admin/stock?productId=${candidate.productId}`]),
    session,
  );
  const outcomes = candidates.map((candidate, i) => {
    const listed = firstList(lists[2 * i]).find((variant) => variant.variantId === candidate.variantId);
    if (!listed || !listed.price || listed.price.gross !== candidate.initialPrice || listed.price.vatRateOutdated) {
      return { reason: 'the price of the panel differs from the offer' };
    }
    // A reservation (an order not paid yet) is released or committed by the shop during the run, which the restore of the
    // initial values cannot tell from a change of the scenario (docs/features/perf-writes/spec.md, R4).
    const stocked = firstList(lists[2 * i + 1]).find((variant) => variant.variantId === candidate.variantId);
    if (stocked && stocked.stock && stocked.stock.reserved > 0) {
      return { reason: 'a reservation at the start' };
    }
    // The initial price first; only a purchasable variant gets other prices.
    const prices = [candidate.initialPrice, ...(candidate.purchasable ? allowedPrices(candidate.initialPrice).filter((p) => p !== candidate.initialPrice) : [])];
    return { candidate, version: listed.price.version, prices };
  });
  const open = outcomes.filter((outcome) => outcome.reason === undefined);
  // At the other prices only the total counts (the window), so the first page is enough.
  const found = findAll(open.flatMap((outcome) => outcome.prices.map((price, k) => ({ variant: outcome.candidate, price, totalOnly: k > 0 }))));
  let at = 0;
  for (const outcome of open) {
    const results = found.slice(at, at + outcome.prices.length);
    at += outcome.prices.length;
    outcome.verdict = (() => {
      const [atStart, ...others] = results;
      if (atStart.error) {
        throw new Error(`setup: ${atStart.error}`);
      }
      if (atStart.total >= RESULT_WINDOW || atStart.found !== outcome.candidate.purchasable) {
        return { reason: atStart.total >= RESULT_WINDOW ? 'the query is beyond the window' : INDEX_DIFFERS };
      }
      for (const other of others) {
        if (other.error) {
          throw new Error(`setup: ${other.error}`);
        }
        if (other.total >= RESULT_WINDOW) {
          return { reason: 'the query is beyond the window' };
        }
      }
      return { checked: { ...outcome.candidate, priceVersion: outcome.version } };
    })();
  }
  return outcomes.map((outcome) => (outcome.reason !== undefined ? outcome : outcome.verdict));
}

// The candidates checked in waves of at most VERIFY_AT_ONCE, in a random order, until `wanted` passed; the reasons of the ones left
// out are counted up to that point, as when they are checked one by one.
const VERIFY_AT_ONCE = 24;

function verified(candidates, wanted, session, skipped) {
  const out = [];
  const order = shuffled(candidates);
  const started = Date.now();
  let logged = started;
  for (let from = 0; from < order.length && out.length < wanted; ) {
    const wave = order.slice(from, from + Math.min(VERIFY_AT_ONCE, wanted - out.length));
    from += wave.length;
    // The progress once a minute, so a setup cut by its setupTimeout shows how far it got.
    if (Date.now() - logged >= 60 * 1000) {
      logged = Date.now();
      console.log(`setup: ${out.length} of ${wanted} variants verified, ${from - wave.length} candidates checked in ${Math.round((logged - started) / 1000)} s`);
    }
    for (const outcome of verifyAll(wave, session)) {
      if (out.length >= wanted) {
        break;
      }
      if (outcome.reason !== undefined) {
        count(skipped, outcome.reason);
      } else {
        out.push(outcome.checked);
      }
    }
  }
  return out;
}

// The sample {probes, bulk, unstocked} and the counts of the variants left out by reason. settings: size, unstockedShare,
// priceProbes, discoverProducts.
export function discoverSample(session, settings) {
  const skipped = {};
  const unstockedWanted = Math.round(settings.size * settings.unstockedShare);
  const stockedWanted = settings.size - unstockedWanted;
  const discoveryStarted = Date.now();
  const fromSitemap = candidatesOf(sitemapProducts(settings.discoverProducts), skipped);
  let unstocked = fromSitemap.unstocked;
  // The stock list of the panel only when the sitemap gave too few candidates without stock (a few are left out when verified).
  if (unstockedWanted > 0 && unstocked.length < 2 * unstockedWanted) {
    const known = new Set(unstocked.map((variant) => variant.variantId));
    const more = candidatesOf(outOfStockProducts(session, settings.discoverProducts), skipped).unstocked.filter((variant) => !known.has(variant.variantId));
    unstocked = [...unstocked, ...more];
  }
  console.log(
    `setup: ${fromSitemap.stocked.length} purchasable and ${unstocked.length} candidates without stock found in ${Math.round((Date.now() - discoveryStarted) / 1000)} s`,
  );
  const candidates = {
    stocked: verified(fromSitemap.stocked, stockedWanted, session, skipped),
    unstocked: verified(unstocked, unstockedWanted, session, skipped),
  };
  if (skipped[INDEX_DIFFERS] > 0) {
    console.warn(
      `setup: WARNING ${skipped[INDEX_DIFFERS]} candidates left out because the index differs from the offer at the start: the index may lag or be inconsistent with the database (W13), e.g. after an interrupted run; check the queue and \`failed\` (load/README.md)`,
    );
  }
  return { ...chooseSample(candidates, settings, Math.random), skipped };
}

// Stops the run unless the token is of an administrator (price changes need one).
export function requireAdministrator(session) {
  const me = getJson('/api/v1/admin/me', session);
  if (!me.roles.includes('admin')) {
    throw new Error(`the token is of '${me.username}' with the roles ${me.roles.join(', ') || '(none)'}: price changes need an administrator`);
  }
}

// The sample as one list of variants, each with its part (price_probe, bulk, unstocked), and the counts of the variants left out.
// `rate` is WRITE_RATE: the open model needs purchasable variants beyond the price probes.
export function sampleVariants(session, settings, rate) {
  if (rate > 0 && settings.size - Math.round(settings.size * settings.unstockedShare) <= settings.priceProbes) {
    throw new Error('the open model needs purchasable variants beyond the price probes: raise WRITE_SAMPLE or lower WRITE_PRICE_PROBES');
  }
  const sample = discoverSample(session, settings);
  const parts = [['price_probe', sample.probes], ['bulk', sample.bulk], ['unstocked', sample.unstocked]];
  const variants = parts.flatMap(([part, list]) => list.map((variant) => ({ ...variant, part })));
  console.log(
    `setup: sample of ${variants.length} variants (${sample.bulk.length} bulk, ${sample.probes.length} price probes, ${sample.unstocked.length} without stock); left out: ${JSON.stringify(sample.skipped)}`,
  );
  console.log(`setup: sample ${JSON.stringify(variants.map((variant) => variant.variantId))}`);
  return { variants, skipped: sample.skipped };
}
