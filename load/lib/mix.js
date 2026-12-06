import { number, text } from './env.js';
import { phraseAt, phraseCount, pick, pickWeighted, poolSize, slugAt } from './data.js';
import { below, Zipf } from './random.js';
import { RESULT_WINDOW } from './write-state.js';

// The mix of what the visitors ask for: which product, which category and page, which phrase and filters of the search. Shared by
// the pages of the store (lib/flows.js) and the listings of the API (shop.js). Every function draws from the generator `random`
// of the iteration (lib/random.js). The share of every kind of page (W10, the MIX of lib/config.js) is not decided here.
//
// TRAFFIC chooses the model of the pages of the store (load/README.md, "Model ruchu"):
//   realistic (default)  people ask for the popular things far more often than for the rest (Zipf with the exponent ZIPF_S over
//                        the products of the catalog, the categories of a level, the phrases and the options), mostly the first
//                        page of a listing; BOT_SHARE of the visits of products and categories are crawlers, which walk the pool
//                        and the pages of the listings evenly
//   uniform              every product of the pool, every category of a level and every phrase of a kind equally likely, a tenth of
//                        the listings deep in the results: the even load, without a head for the caches
// The listings of the API (api_listing) keep the uniform mix in both models: they are the cold listings of W9.

export const TRAFFIC = text('TRAFFIC', 'realistic');
if (!['realistic', 'uniform'].includes(TRAFFIC)) {
  throw new Error(`TRAFFIC must be realistic or uniform, got '${TRAFFIC}'`);
}
export const ZIPF_S = number('ZIPF_S', 0.9);
if (!(ZIPF_S > 0)) {
  throw new Error(`ZIPF_S must be above 0, got ${ZIPF_S}`);
}
export const BOT_SHARE = number('BOT_SHARE', 0.3);
if (BOT_SHARE > 1) {
  throw new Error(`BOT_SHARE must be between 0 and 1, got ${BOT_SHARE}`);
}

// The realistic traffic of a measurement needs a pool that stands for the catalog: the whole catalog, or at least this many
// products. A smaller pool folds the tail of the catalog onto few pages, which the caches then keep warm.
export const REALISTIC_POOL = 1000000;

export function checkPool(data) {
  if (TRAFFIC === 'realistic' && !data.pool.complete && data.pool.size < REALISTIC_POOL) {
    throw new Error(
      `setup: TRAFFIC=realistic needs a pool of the whole catalog or of at least ${REALISTIC_POOL} products, got ${data.pool.size} of about ${data.pool.catalog}: ` +
        'read the pool with load/pool.js and give it in POOL_FILE, or run TRAFFIC=uniform',
    );
  }
}

const zipfs = new Map();
// The rank (1..n) of the Zipf distribution with the exponent ZIPF_S; the sampler of every n is made once per virtual user.
function zipfRank(n, random) {
  let zipf = zipfs.get(n);
  if (zipf === undefined) {
    zipf = new Zipf(n, ZIPF_S);
    zipfs.set(n, zipf);
  }
  return zipf.sample(random);
}

const isBot = (random) => TRAFFIC === 'realistic' && random() < BOT_SHARE;

// The slug of a product page. Realistic: a person asks for the product of the rank drawn from Zipf over the whole catalog; the
// pool is in a random order, so the rank is a place in it, and a rank beyond the pool (a pool of 1 million of a catalog of 10)
// folds onto it. A crawler asks for any product of the pool. Uniform: any product of the pool.
export function productSlug(data, random) {
  const size = poolSize(data);
  if (TRAFFIC === 'uniform' || isBot(random)) {
    return slugAt(data, below(random, size));
  }
  return slugAt(data, (zipfRank(Math.max(size, data.pool.catalog), random) - 1) % size);
}

// A category and the page of its listing on the store (the page null for the first one, which the address leaves out).
export function categoryVisit(data, random) {
  if (TRAFFIC === 'uniform') {
    return { path: pickCategory(data.categoryLevels, random).path, page: listingPage(24, random) };
  }
  if (isBot(random)) {
    // A crawler follows the links of the categories and of the pages of the listing: any of them equally.
    const all = data.categoryLevels.flat();
    const page = 1 + below(random, Math.floor(RESULT_WINDOW / 24));
    return { path: all[below(random, all.length)].path, page: page === 1 ? null : page };
  }
  const level = data.categoryLevels[pickWeighted(levelWeights(data.categoryLevels), random)];
  return { path: level[zipfRank(level.length, random) - 1].path, page: humanPage(random) };
}

// Whether a search is filtered: half of them in the uniform model, a fifth in the realistic one.
export function searchFiltered(random) {
  return random() < (TRAFFIC === 'uniform' ? 0.5 : 0.2);
}

// Every sort the store offers (apps/store/src/catalog/listing-query.ts, SORTS); the first one is the default of the search.
const STORE_SORTS = ['trafnosc', 'nazwa', 'cena-rosnaco', 'cena-malejaco', 'najnowsze'];

// The query of the search page of the store (/szukaj?<query>): the phrase and, when filtered, the filters.
export function searchQuery(data, filtered, random) {
  return TRAFFIC === 'uniform' ? uniformSearch(data, filtered, random) : realisticSearch(data, filtered, random);
}

// Realistic: the phrase of the rank drawn from Zipf over the phrases (the broad ones first, lib/data.js rankedPhrases), 5%
// misspelt and 3% without results; filtered with one filter (75%), two (20%) or three (5%) of an option (Zipf over the options),
// a price window, the available ones and a sort other than the default; the page as a person pages.
function realisticSearch(data, filtered, random) {
  const kind = pickWeighted([['phrase', 92], ['typo', 5], ['none', 3]], random);
  const phrase = kind === 'none' ? phraseWithoutResults(random) : phraseAt(data, zipfRank(phraseCount(data), random) - 1);
  let query = `q=${encodeURIComponent(kind === 'typo' ? misspell(phrase, random) : phrase)}`;
  if (filtered) {
    const filters = [['available', 15], ['sort', 20]];
    if (data.options.length > 0) {
      filters.push(['option', 40]);
    }
    if (data.prices.length > 0) {
      filters.push(['price', 25]);
    }
    for (let count = pickWeighted([[1, 75], [2, 20], [3, 5]], random); count > 0 && filters.length > 0; count -= 1) {
      const filter = pickWeighted(filters, random);
      filters.splice(filters.findIndex(([name]) => name === filter), 1);
      query += filterQuery(data, filter, random, () => data.options[zipfRank(data.options.length, random) - 1], STORE_SORTS.slice(1));
    }
  }
  const page = humanPage(random);
  return page === null ? query : `${query}&page=${page}`;
}

// Uniform: a phrase of the kinds of PHRASE_KINDS; filtered with one to three filters equally likely, the page among them.
function uniformSearch(data, filtered, random) {
  let query = `q=${encodeURIComponent(searchPhrase(data, random))}`;
  if (filtered) {
    const filters = ['available', 'sort', 'page'];
    if (data.options.length > 0) {
      filters.push('option');
    }
    if (data.prices.length > 0) {
      filters.push('price');
    }
    for (let count = 1 + below(random, 3); count > 0 && filters.length > 0; count -= 1) {
      query += filterQuery(data, filters.splice(below(random, filters.length), 1)[0], random, () => pick(data.options, random), STORE_SORTS);
    }
  }
  return query;
}

function filterQuery(data, filter, random, option, sorts) {
  switch (filter) {
    case 'option':
      return `&o=${encodeURIComponent(option())}`;
    case 'price': {
      const [from, to] = pick(data.prices, random);
      return `&cena-od=${from}&cena-do=${to}`;
    }
    case 'available':
      return '&dostepne=1';
    case 'sort':
      return `&sort=${pick(sorts, random)}`;
    default:
      return `&page=${listingPage(24, random) || 2}`;
  }
}

// The page a person opens: the first one 80%, the second 10%, the third to the fifth 7%, the sixth to the twentieth 3% (null for
// the first one). The pages deep in the results are asked for by the crawlers.
function humanPage(random) {
  const where = pickWeighted([['first', 80], ['second', 10], ['near', 7], ['far', 3]], random);
  switch (where) {
    case 'first':
      return null;
    case 'second':
      return 2;
    case 'near':
      return 3 + below(random, 3);
    default:
      return 6 + below(random, 15);
  }
}

// The uniform mix of the phrases: the first phrases of the list (the broad ones) are the popular ones, the rest the long tail.
const POPULAR_PHRASES = 50;
export const PHRASE_KINDS = [['popular', 60], ['rare', 25], ['typo', 10], ['none', 5]];

// Two neighbouring letters swapped, as a hurried visitor types; a phrase too short to swap stays as it is.
export function misspell(phrase, random) {
  if (phrase.length < 4) {
    return phrase;
  }
  const i = 1 + below(random, phrase.length - 2);
  return `${phrase.slice(0, i - 1)}${phrase[i]}${phrase[i - 1]}${phrase.slice(i + 1)}`;
}

// A phrase that matches no product: consonants only, so no word of the catalog is near it.
export function phraseWithoutResults(random) {
  const letters = 'bcdfghjklmnpqrstvwxz';
  let word = '';
  for (let i = 0; i < 7; i += 1) {
    word += letters[below(random, letters.length)];
  }
  return word;
}

// A phrase of the uniform mix: popular (one of the first POPULAR_PHRASES), rare (one of the rest), misspelt or without results.
export function searchPhrase(data, random, kind = pickWeighted(PHRASE_KINDS, random)) {
  const count = phraseCount(data);
  const head = Math.min(POPULAR_PHRASES, count);
  const popular = () => phraseAt(data, below(random, head));
  const rare = () => (count > head ? phraseAt(data, head + below(random, count - head)) : popular());
  switch (kind) {
    case 'popular':
      return popular();
    case 'rare':
      return rare();
    case 'typo':
      return misspell(random() < 0.5 ? popular() : rare(), random);
    default:
      return phraseWithoutResults(random);
  }
}

// The levels of the tree with their weights: roots 20%, the middle levels 30%, the leaves 50% (an empty level gives its share to
// the others). `levels` is what the setup groups (lib/data.js): [roots, middle, leaves] of {id, path}.
function levelWeights(levels) {
  return [[0, 20], [1, 30], [2, 50]].filter(([level]) => levels[level].length > 0);
}

// A category of the uniform mix: a level by its weight, any category of it.
export function pickCategory(levels, random) {
  return pick(levels[pickWeighted(levelWeights(levels), random)], random);
}

// The page of a listing of the uniform mix: mostly the first, sometimes the next few, one in ten deep in the results (up to the
// result window). Null for the first page, which the address leaves out.
export function listingPage(perPage, random) {
  const last = Math.floor(RESULT_WINDOW / perPage);
  const where = pickWeighted([['first', 70], ['next', 20], ['deep', 10]], random);
  if (where === 'first') {
    return null;
  }
  if (where === 'next') {
    return 2 + below(random, 4);
  }
  return 20 + below(random, last - 19);
}
