// The pool of the pages of a measurement (load/README.md, "Pula"): POOL_PRODUCTS product paths /p<id>-<slug> read once from the sitemap of the
// store, in an order drawn with LOAD_SEED, the phrases of the search made of them and the facets of the listings the visitors filter
// (lib/facets.js: the search of the first FACET_PHRASES phrases and every category), written to POOL_OUT. The facets are read here,
// before the warm-up and the measurement, so that choosing the filters asks the shop for nothing during the run. The scripts that browse the
// store (warmup.js, saturate.js, steady.js, shop.js) load the file given in POOL_FILE into a SharedArray: one copy in the process of
// k6, so the pool of a catalog of 10 million can be a million products without a copy in every virtual user. The same seed and the
// same catalog give the same file, so the warm-up and the measurement ask for the same products with the same popularity.
//
//   STORE_URL, STORE_HOST, API_URL     as in the other scripts (lib/config.js)
//   LOAD_SEED (1)                      the seed of every draw (lib/random.js); the scripts that load the file must have the same
//   POOL_PRODUCTS (1000000)            the product paths of the pool: the whole catalog when it is smaller
//   POOL_CHUNKS (200)                  the most chunks of the sitemap to read (an equal share of each; about 1.2 MB each at 10 000
//                                      products a chunk)
//   POOL_PHRASES (100000)              the most phrases of the search, the broad ones first
//   POOL_OUT (/out/pool.json)          the file to write
//
// Exit code (k6): 0 the file written; 107 the sitemap could not be read or named no products, or the API refused a listing.
import { number, text } from './lib/config.js';
import { categoryNodes, rankedPhrases, readPagePool } from './lib/data.js';
import { readFacets } from './lib/facets.js';
import { apiGet } from './lib/http.js';
import { LOAD_SEED } from './lib/random.js';
import { productSlugOf } from './lib/sitemap.js';

const products = Math.floor(number('POOL_PRODUCTS', 1000000));
const chunks = Math.max(1, Math.floor(number('POOL_CHUNKS', 200)));
const phrases = Math.floor(number('POOL_PHRASES', 100000));
const out = text('POOL_OUT', '/out/pool.json');
// The phrases whose search has its facets in the file, the broad ones first: with Zipf (0.9) over 100 000 phrases about half of the
// searches, and the ones the visitors filter (lib/mix.js).
const FACET_PHRASES = 2000;

export const options = {
  scenarios: { pool: { executor: 'shared-iterations', vus: 1, iterations: 1, maxDuration: '1m' } },
  setupTimeout: '30m',
};

export function setup() {
  const pool = readPagePool(products, chunks);
  if (pool.products.length === 0) {
    throw new Error('pool: the sitemap names no products; is the demo data loaded?');
  }
  const ranked = rankedPhrases(pool.products.map((path) => productSlugOf(path).replace(/-/g, ' ')), phrases);
  const nodes = categoryNodes(apiGet('/api/v1/categories'));
  const facets = readFacets(ranked.slice(0, FACET_PHRASES), nodes.map((node) => node.id));
  return {
    meta: { seed: LOAD_SEED, catalog: pool.catalog, complete: pool.complete, size: pool.products.length },
    products: pool.products,
    phrases: ranked,
    phraseFacets: facets.phrases,
    categoryFacets: facets.categories.map((facet, i) => ({ path: nodes[i].path, ...facet })),
  };
}

export default function () {}

export function handleSummary(summary) {
  const pool = summary.setup_data;
  if (!pool || !pool.meta) {
    return { stdout: 'pool: no pool written (the setup failed; above)\n' };
  }
  // The keys in a fixed order (the setup data comes back from k6 in any order), so the same pool is the same file.
  const { seed, catalog, complete, size } = pool.meta;
  const order = (facet) => ({ pages: facet.pages, price: facet.price, available: facet.available, options: facet.options, categories: facet.categories });
  const file = JSON.stringify({
    meta: { seed, catalog, complete, size },
    products: pool.products,
    phrases: pool.phrases,
    phraseFacets: pool.phraseFacets.map(order),
    categoryFacets: pool.categoryFacets.map((facet) => ({ path: facet.path, ...order(facet) })),
  });
  const short = pool.meta.size < products && !pool.meta.complete ? ` (fewer than POOL_PRODUCTS ${products}: the chunks read were shorter than their share; raise POOL_CHUNKS)` : '';
  const line = `pool: ${pool.meta.size} products${short} (${pool.meta.complete ? 'the whole catalog' : `of a catalog of about ${pool.meta.catalog}`}), ${pool.phrases.length} phrases, the facets of ${pool.phraseFacets.length} phrases and ${pool.categoryFacets.length} categories, LOAD_SEED ${pool.meta.seed}: ${out}\n`;
  return { stdout: line, [out]: file };
}
