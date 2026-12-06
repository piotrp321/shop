// The pool of the pages of a measurement (load/README.md, "Pula"): POOL_PRODUCTS slugs of /p/<slug> read once from the sitemap of the
// store, in an order drawn with LOAD_SEED, and the phrases of the search made of them, written to POOL_OUT. The scripts that browse the
// store (warmup.js, saturate.js, steady.js, shop.js) load the file given in POOL_FILE into a SharedArray: one copy in the process of
// k6, so the pool of a catalog of 10 million can be a million products without a copy in every virtual user. The same seed and the
// same catalog give the same file, so the warm-up and the measurement ask for the same products with the same popularity.
//
//   STORE_URL, STORE_HOST, API_URL     as in the other scripts (lib/config.js)
//   LOAD_SEED (1)                      the seed of every draw (lib/random.js); the scripts that load the file must have the same
//   POOL_PRODUCTS (1000000)            the slugs of the pool: the whole catalog when it is smaller
//   POOL_CHUNKS (200)                  the most chunks of the sitemap to read (an equal share of each; about 1.2 MB each at 10 000
//                                      products a chunk)
//   POOL_PHRASES (100000)              the most phrases of the search, the broad ones first
//   POOL_OUT (/out/pool.json)          the file to write
//
// Exit code (k6): 0 the file written; 107 the sitemap could not be read or named no products.
import { number, text } from './lib/config.js';
import { rankedPhrases, readPagePool } from './lib/data.js';
import { LOAD_SEED } from './lib/random.js';

const products = Math.floor(number('POOL_PRODUCTS', 1000000));
const chunks = Math.max(1, Math.floor(number('POOL_CHUNKS', 200)));
const phrases = Math.floor(number('POOL_PHRASES', 100000));
const out = text('POOL_OUT', '/out/pool.json');

export const options = {
  scenarios: { pool: { executor: 'shared-iterations', vus: 1, iterations: 1, maxDuration: '1m' } },
  setupTimeout: '30m',
};

export function setup() {
  const pool = readPagePool(products, chunks);
  if (pool.slugs.length === 0) {
    throw new Error('pool: the sitemap names no products; is the demo data loaded?');
  }
  return {
    meta: { seed: LOAD_SEED, catalog: pool.catalog, complete: pool.complete, size: pool.slugs.length },
    slugs: pool.slugs,
    phrases: rankedPhrases(pool.slugs.map((slug) => slug.replace(/-/g, ' ')), phrases),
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
  const file = JSON.stringify({ meta: { seed, catalog, complete, size }, slugs: pool.slugs, phrases: pool.phrases });
  const short = pool.meta.size < products && !pool.meta.complete ? ` (fewer than POOL_PRODUCTS ${products}: the chunks read were shorter than their share; raise POOL_CHUNKS)` : '';
  const line = `pool: ${pool.meta.size} products${short} (${pool.meta.complete ? 'the whole catalog' : `of a catalog of about ${pool.meta.catalog}`}), ${pool.phrases.length} phrases, LOAD_SEED ${pool.meta.seed}: ${out}\n`;
  return { stdout: line, [out]: file };
}
