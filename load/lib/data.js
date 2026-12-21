import { SharedArray } from 'k6/data';
import { number, positiveInteger, storeHost, storeUrl, text } from './config.js';
import { readFacets } from './facets.js';
import { apiGet, apiGetOrNull } from './http.js';
import { below, LOAD_SEED, RUN_SEED, seeded, shuffled } from './random.js';
import { productIdOf, productSlugOf, sitemapChunkKeys, sitemapChunkProducts } from './sitemap.js';

const OFFERS_AT_ONCE = 48; // the most product ids of one product-offers call

// The phrases of the search one name gives: its words of 4 characters or more that are not only digits (a number that tells
// two slugs apart is not what people search for) and its first two words.
function phrasesOfName(name) {
  const words = name.toLowerCase().split(/[\s,.\-()/]+/).filter((word) => word.length >= 4 && /\D/.test(word));
  const phrases = new Set(words);
  if (words.length >= 2) {
    phrases.add(`${words[0]} ${words[1]}`);
  }
  return phrases;
}

// The phrases of the names, the ones most names share first (a broad word is asked for more often than a word of one product;
// lib/mix.js takes the order for the rank of popularity), at most `limit` of them. Equal counts are in the order of the text.
export function rankedPhrases(names, limit) {
  const count = new Map();
  for (const name of names) {
    for (const phrase of phrasesOfName(name)) {
      count.set(phrase, (count.get(phrase) || 0) + 1);
    }
  }
  return [...count.entries()]
    .sort((a, b) => b[1] - a[1] || (a[0] < b[0] ? -1 : a[0] > b[0] ? 1 : 0))
    .slice(0, limit)
    .map(([phrase]) => phrase);
}

// Up to `count` items of the list, chosen at random (the generator `random`), in random order.
function sample(list, count, random) {
  return shuffled(list, random).slice(0, count);
}

export function categoryNodes(nodes) {
  return nodes.flatMap((node) => [{ id: node.id, path: node.path, leaf: (node.children || []).length === 0, root: !node.path.includes('/') }, ...categoryNodes(node.children || [])]);
}

// The categories by the level of the tree, for lib/mix.js pickCategory: [roots, middle levels, leaves] of {id, path}.
function categoryLevels(nodes) {
  const strip = ({ id, path }) => ({ id, path });
  return [nodes.filter((n) => n.root).map(strip), nodes.filter((n) => !n.root && !n.leaf).map(strip), nodes.filter((n) => !n.root && n.leaf).map(strip)];
}

// The keys of the chunks of the sitemap to read the products from: the ones given in DISCOVER_CHUNKS (separated with commas;
// the keys are base64url text), else DISCOVER_CHUNK_COUNT of them chosen at random (LOAD_SEED) from the index of the sitemap of the store (/sitemap.xml).
function chunkKeys() {
  const given = text('DISCOVER_CHUNKS', '').split(',').map((key) => key.trim()).filter((key) => key !== '');
  if (given.length > 0) {
    return given;
  }
  return sample(sitemapChunkKeys(storeUrl, storeHost), positiveInteger('DISCOVER_CHUNK_COUNT', 3), seeded('setup', 'chunks'));
}

// The pool of the pages of the store: the paths /p<id>-<slug> of the products and the phrases of the search made of them. Unlike the products of
// the cart and the checkout it needs no details and no stock, only the sitemap, so it can be big and wide. A small pool would be
// served from the caches (Varnish, Elasticsearch) after the first visits and make the results better than a visitor of a big
// catalog gets, so lib/mix.js refuses the realistic traffic of a measurement on a pool that does not stand for the catalog.
//
// readPagePool(wanted, maxChunks, keysOf, productsOf): up to `wanted` product paths from up to `maxChunks` chunks chosen at random from all the chunks of the
// sitemap, an equal share of each, in a random order (the rank of popularity of lib/mix.js is the place in this order). Every
// draw is seeded with LOAD_SEED, so the same seed and the same catalog give the same pool to every script and every run: the
// warm-up warms what the measurement asks for. `catalog` is the number of the published products (exact when every chunk was
// read, else the chunks times the longest chunk read), `complete` whether the pool is the whole catalog. keysOf and productsOf read
// the index and a chunk of the sitemap (a test gives its own).
export function readPagePool(wanted, maxChunks, keysOf = () => sitemapChunkKeys(storeUrl, storeHost), productsOf = (key) => sitemapChunkProducts(storeUrl, storeHost, key)) {
  if (wanted <= 0) {
    return { products: [], catalog: 0, complete: false };
  }
  const random = seeded('setup', 'pool');
  const all = keysOf();
  const keys = all.length <= maxChunks ? all : sample(all, maxChunks, random);
  // A tenth more of every chunk, so that the chunks shorter than their share (unpublished products) still fill the pool.
  const perChunk = Math.ceil((wanted * 1.1) / keys.length);
  let read = 0;
  let longest = 0;
  let products = [];
  for (const key of keys) {
    const chunk = productsOf(key);
    read += chunk.length;
    longest = Math.max(longest, chunk.length);
    for (const path of sample(chunk, perChunk, random)) {
      products.push(path);
    }
  }
  products = shuffled(products, random).slice(0, wanted);
  const everyChunk = keys.length === all.length;
  return { products, catalog: everyChunk ? read : all.length * longest, complete: everyChunk && products.length === read };
}

// The setup reads a small pool by itself: DISCOVER_PAGE_PRODUCTS product paths (5000; 0: only the products of readProducts) from up to
// 50 chunks and PAGE_PHRASES phrases; every virtual user keeps a copy of the data of the setup, so they are limited. A pool of a
// measurement of a big catalog is read once by load/pool.js into the file POOL_FILE, which every script loads into a SharedArray
// (one copy in the process of k6, whatever the number of virtual users).
const PAGE_CHUNKS = 50;
const PAGE_PHRASES = 2000;
// The setup without POOL_FILE reads the facets of this many phrases, the broad ones first (load/pool.js: FACET_PHRASES).
const SETUP_FACET_PHRASES = 100;

const POOL_FILE = text('POOL_FILE', '');
let poolContent = null;
function facetsOfFile(key) {
  const facets = poolFile()[key];
  if (!Array.isArray(facets)) {
    throw new Error(`POOL_FILE ${POOL_FILE} has no facets of the listings (${key}): read the pool again with load/pool.js`);
  }
  return facets;
}
function poolFile() {
  if (poolContent === null) {
    poolContent = JSON.parse(open(POOL_FILE));
  }
  return poolContent;
}
const filePool = POOL_FILE === ''
  ? null
  : {
    meta: new SharedArray('pool-meta', () => [poolFile().meta])[0],
    products: new SharedArray('pool-products', () => poolFile().products),
    phrases: new SharedArray('pool-phrases', () => poolFile().phrases),
    phraseFacets: new SharedArray('pool-phrase-facets', () => facetsOfFile('phraseFacets')),
    categoryFacets: new SharedArray('pool-category-facets', () => facetsOfFile('categoryFacets')),
  };
poolContent = null;
if (filePool !== null && filePool.meta.seed !== LOAD_SEED) {
  throw new Error(`POOL_FILE ${POOL_FILE} was read with LOAD_SEED=${filePool.meta.seed}, the run has LOAD_SEED=${LOAD_SEED}: read the pool again (load/pool.js) or give the same seed`);
}

// The product paths and the phrases of the pool: those of POOL_FILE, else those of the data of the setup.
function pageProducts(data) {
  return filePool === null ? data.products : filePool.products;
}

function pagePhrases(data) {
  return filePool === null ? data.phrases : filePool.phrases;
}

export function poolSize(data) {
  return pageProducts(data).length;
}

export function productAt(data, i) {
  return pageProducts(data)[i];
}

export function phraseCount(data) {
  return pagePhrases(data).length;
}

export function phraseAt(data, i) {
  return pagePhrases(data)[i];
}

// The facets of the search of the first phrases (lib/facets.js): phraseFacetCount of them, the phrase of the same place.
export function phraseFacetCount(data) {
  return (filePool === null ? data.phraseFacets : filePool.phraseFacets).length;
}

export function phraseFacetsAt(data, i) {
  return (filePool === null ? data.phraseFacets : filePool.phraseFacets)[i];
}

// The facets of the listing of a category of data.categoryLevels, or null when they were not read.
export function categoryFacets(data, category) {
  if (category.facets === undefined) {
    return null;
  }
  return (filePool === null ? data.categoryFacets : filePool.categoryFacets)[category.facets];
}

// The products of the chunks: DISCOVER_PRODUCTS of them in all (the share of every chunk is equal), chosen at random from
// the product paths of the chunks, and for each its id, name and variants from the API (the sitemap gives only the path).
function readProducts(keys) {
  const random = seeded('setup', 'products');
  const wanted = positiveInteger('DISCOVER_PRODUCTS', 60);
  const perChunk = Math.ceil(wanted / keys.length);
  const paths = [];
  for (const key of keys) {
    let chunk;
    try {
      chunk = sitemapChunkProducts(storeUrl, storeHost, key);
    } catch (error) {
      // Only a 404 says that the key is not one of the chunk files; a 5xx or a timeout is the store, not the key.
      const hint = error.status === 404 ? '; is it a key of a chunk file /sitemaps/products/<key>.xml of the sitemap?' : '';
      throw new Error(`setup: the chunk '${key}' cannot be read (${error.message})${hint}`);
    }
    paths.push(...sample(chunk, perChunk, random));
  }
  const products = [];
  for (const path of paths.slice(0, wanted)) {
    // A product that vanished since the sitemap was read is skipped.
    const details = apiGetOrNull(`/api/v1/products/${productIdOf(path)}`);
    if (details !== null) {
      // The main category (the last crumb) and the values of the axes of every variant: what the variant query of shop.js needs.
      const crumbs = details.breadcrumb || [];
      const axes = details.variantAxes || [];
      const options = Object.fromEntries((details.variants || []).map((variant) => [variant.variantId, axes.map((axis, i) => [axis, variant.values[i]])]));
      products.push({ id: details.id, slug: details.slug, name: details.name, categoryId: crumbs.length > 0 ? crumbs[crumbs.length - 1].id : null, options });
    }
  }
  return products;
}

// The input of a run, read from the public API: the paths of the categories, the paths of the products, the phrases and
// the facets of the listings and the variants that can be bought now. The products come from a few chunks of the sitemap chosen
// at random (the whole catalog is never listed), the pool of the pages from POOL_FILE or from readPagePool, the phrases from the
// pool, the facets of the listings from POOL_FILE or read here (lib/facets.js: the first SETUP_FACET_PHRASES phrases and every
// category). Every draw is seeded with LOAD_SEED (lib/random.js). The options of the
// run (the environment of k6): DISCOVER_CHUNKS (the keys of the chunks, separated with commas, instead of the random ones),
// DISCOVER_CHUNK_COUNT (3), DISCOVER_PRODUCTS (60), DISCOVER_PAGE_PRODUCTS (5000, the pool of the pages without POOL_FILE),
// POOL_FILE. Nothing is listed here by hand; an empty catalog stops the run.
export function discover() {
  const nodes = categoryNodes(apiGet('/api/v1/categories'));
  const categories = nodes.map((node) => node.path);
  const providers = apiGet('/api/v1/payment-providers').map((provider) => provider.code);

  const keys = chunkKeys();
  const products = readProducts(keys);

  const productOf = {};
  for (const product of products) {
    productOf[product.id] = product;
  }
  const variants = [];
  let variantCount = 0;
  for (let from = 0; from < products.length; from += OFFERS_AT_ONCE) {
    const ids = products.slice(from, from + OFFERS_AT_ONCE).map((product) => `productId=${product.id}`).join('&');
    for (const offer of apiGet(`/api/v1/product-offers?${ids}`).items) {
      variantCount += offer.variants.length;
      for (const variant of offer.variants) {
        if (variant.purchasable) {
          const product = productOf[offer.productId];
          variants.push({
            variantId: variant.variantId,
            productId: offer.productId,
            slug: product.slug,
            gross: variant.gross,
            // A variant in a promotion active now: its price is locked (409), so the writes of the price skip it.
            promoted: Boolean(variant.promotion),
            categoryId: product.categoryId,
            options: product.options[variant.variantId] || [],
          });
        }
      }
    }
  }

  const setupPool = filePool === null ? readPagePool(Math.max(0, Math.floor(number('DISCOVER_PAGE_PRODUCTS', 5000))), PAGE_CHUNKS) : null;
  const pagePaths = setupPool === null ? [] : setupPool.products.length > 0 ? setupPool.products : products.map((product) => `/p${product.id}-${product.slug}`);
  const phrases = filePool === null ? rankedPhrases(pagePaths.map((path) => productSlugOf(path).replace(/-/g, ' ')), PAGE_PHRASES) : [];
  const facets = filePool === null ? readFacets(phrases.slice(0, SETUP_FACET_PHRASES), nodes.map((node) => node.id)) : null;
  // The place of the facets of every category: in the file by its path, else in the order of the tree.
  const facetsOf = new Map();
  if (filePool === null) {
    nodes.forEach((node, i) => facetsOf.set(node.path, i));
  } else {
    for (let i = 0; i < filePool.categoryFacets.length; i += 1) {
      facetsOf.set(filePool.categoryFacets[i].path, i);
    }
  }
  const withFacets = (category) => (facetsOf.has(category.path) ? { ...category, facets: facetsOf.get(category.path) } : category);
  const pool = filePool !== null
    ? { source: POOL_FILE, size: filePool.products.length, catalog: filePool.meta.catalog, complete: filePool.meta.complete, phrases: filePool.phrases.length }
    : { source: 'setup', size: pagePaths.length, catalog: setupPool.catalog, complete: setupPool.complete, phrases: phrases.length };
  // The order of the categories in a level is the rank of their popularity in lib/mix.js.
  const order = seeded('setup', 'order');
  const data = {
    categories,
    categoryLevels: categoryLevels(nodes).map((level) => shuffled(level, order).map(withFacets)),
    products: pagePaths,
    phrases,
    pool,
    phraseFacets: facets === null ? [] : facets.phrases,
    categoryFacets: facets === null ? [] : facets.categories,
    variants,
    providers,
    counts: { categories: categories.length, chunks: keys.length, products: products.length, pageProducts: pool.size, variants: variantCount, purchasable: variants.length },
  };
  console.log(`setup: ${data.counts.products} products from ${data.counts.chunks} chunks of the sitemap, a pool of ${pool.size} pages (${pool.source}; ${pool.complete ? 'the whole catalog' : `of a catalog of about ${pool.catalog}`}), ${pool.phrases} search phrases, ${data.counts.purchasable} purchasable variants, the facets of ${phraseFacetCount(data)} phrases and ${facetsOf.size} categories, LOAD_SEED ${LOAD_SEED}, RUN_SEED ${RUN_SEED}`);
  for (const [what, size] of [['categories', data.categories.length], ['products', pool.size], ['search phrases', pool.phrases], ['purchasable variants', data.variants.length], ['payment providers', data.providers.length]]) {
    if (size === 0) {
      throw new Error(`setup: the API returned no ${what}; is the demo data loaded?`);
    }
  }
  return data;
}

export function pick(list, random = Math.random) {
  return list[below(random, list.length)];
}

// One of the [name, weight] pairs, by weight.
export function pickWeighted(pairs, random = Math.random) {
  const sum = pairs.reduce((total, pair) => total + pair[1], 0);
  let rest = random() * sum;
  for (const [name, weight] of pairs) {
    rest -= weight;
    if (rest < 0) {
      return name;
    }
  }
  return pairs[pairs.length - 1][0];
}
