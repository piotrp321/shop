import { number, text } from './env.js';
import { categoryFacets, phraseAt, phraseCount, phraseFacetCount, phraseFacetsAt, pick, pickWeighted, poolSize, productAt } from './data.js';
import { PER_PAGE } from './facets.js';
import { below, Zipf } from './random.js';
import { RESULT_WINDOW } from './write-state.js';

// The mix of what the visitors ask for: which product, which category, phrase, filters, sort and page of a listing. Shared by
// the pages of the store (lib/flows.js) and the listings of the API (shop.js). Every function draws from the generator `random`
// of the iteration (lib/random.js). The share of every kind of page (W10, the MIX of lib/config.js) is not decided here.
//
// TRAFFIC chooses the model of the pages of the store (load/README.md, "Model ruchu"):
//   realistic (default)  people ask for the popular things far more often than for the rest (Zipf with the exponent ZIPF_S over
//                        the products of the catalog, the categories of a level, the phrases and the values of an option), mostly
//                        the first page of a listing, filters in a few of them; BOT_SHARE of the visits of products and categories are crawlers, which walk the pool
//                        and the pages of the listings evenly
//   uniform              every product of the pool, every category of a level and every phrase of a kind equally likely, half of
//                        the listings filtered, a tenth deep in the results: the even load, without a head for the caches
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

// The path /p<id>-<slug> of a product page. Realistic: a person asks for the product of the rank drawn from Zipf over the whole catalog; the
// pool is in a random order, so the rank is a place in it, and a rank beyond the pool (a pool of 1 million of a catalog of 10)
// folds onto it. A crawler asks for any product of the pool. Uniform: any product of the pool.
export function productPath(data, random) {
  const size = poolSize(data);
  if (TRAFFIC === 'uniform' || isBot(random)) {
    return productAt(data, below(random, size));
  }
  return productAt(data, (zipfRank(Math.max(size, data.pool.catalog), random) - 1) % size);
}

// The listings of the store (/<category path> and /szukaj/<phrase>) and their filters. A listing is filtered (filters or a sort other than the
// default) in FILTERED of the visits of people; the filters come from the facets of that listing (lib/facets.js), read before
// the run, so they are values the store offers on that page and their combinations are those a visitor can click. Several
// filters at once still narrow the result together, so some of the filtered listings end empty, as they do for people.
const FILTERED = { realistic: 0.15, uniform: 0.5 };
// Realistic: the number of filters at once and the kind of every one of them (the category only on the search); a sort other
// than the default in SORTED of the visits of a listing, with or without filters.
const FILTER_COUNT = [[1, 75], [2, 20], [3, 5]];
const FILTER_KINDS = [['price', 40], ['option', 40], ['available', 10], ['category', 10]];
const SORTED = 0.05;
// The sorts of the store (apps/store/src/catalog/listing-query.ts, SORTS) but the relevance, by their share among the visits that
// change the sort. The relevance is the default of the search and exists only with a phrase, the name is the default of a category.
const SORT_SHARES = [['cena-rosnaco', 40], ['cena-malejaco', 25], ['najnowsze', 25], ['nazwa', 10]];

// A category of the tree and the address of its listing on the store: `path` (/<category path>, with /<page> from the second page
// on), `listing` (the category path), `page` (1 for the first), `query` ('' or '?<filters>', the filters of the store stay in the
// query) and whether the listing filters or sorts.
// `filtered` true or false makes a person filter or not (load/smoke.js); left out, the model decides.
export function categoryVisit(data, random, filtered = undefined) {
  if (TRAFFIC === 'uniform') {
    const category = pickCategory(data.categoryLevels, random);
    const facets = categoryFacets(data, category);
    const chosen = random() < FILTERED.uniform;
    const filters = (filtered ?? chosen) ? uniformFilters(facets, 'category', random) : [];
    const page = listingPage(PER_PAGE, random, lastPage(facets));
    return visitOf(category.path, `/${category.path}`, filters, page);
  }
  if (filtered === undefined && isBot(random)) {
    // A crawler follows the links of the categories and of the pages of the listing: any of them equally, up to the last page.
    const all = data.categoryLevels.flat();
    const category = all[below(random, all.length)];
    const page = 1 + below(random, lastPage(categoryFacets(data, category)));
    return visitOf(category.path, `/${category.path}`, [], page === 1 ? null : page);
  }
  const level = data.categoryLevels[pickWeighted(levelWeights(data.categoryLevels), random)];
  const category = level[zipfRank(level.length, random) - 1];
  const facets = categoryFacets(data, category);
  return visitOf(category.path, `/${category.path}`, realisticFilters(facets, 'category', random, filtered), humanPage(random, lastPage(facets)));
}

// The address of the search page of the store: `path` (/szukaj/<phrase>, with /<page> from the second page on), `listing` (the
// phrase), `page`, `query` and whether it filters or sorts; `filtered` as in categoryVisit.
export function searchVisit(data, random, filtered = undefined) {
  return TRAFFIC === 'uniform' ? uniformSearch(data, random, filtered) : realisticSearch(data, random, filtered);
}

// The page is a part of the path (/<base>/<page>), never of the query. The uniform search takes the page for one of its filters
// (`page=<n>` in `filters`), which moves into the path here but still makes the visit filtered. Realistic: a filter that narrows
// the list (anything but the sort) keeps the first page: the pages are known only without filters, and a page past the last one
// is a 404. The uniform mix keeps its even pages.
function visitOf(listing, base, filters, page) {
  const inPath = filters.find((filter) => filter.startsWith('page='));
  const params = filters.filter((filter) => !filter.startsWith('page='));
  const narrowed = TRAFFIC !== 'uniform' && params.some((filter) => !filter.startsWith('sort='));
  const n = narrowed ? null : inPath === undefined ? page : Number(inPath.slice('page='.length));
  return {
    path: n === null || n === 1 ? base : `${base}/${n}`,
    listing,
    page: n === null ? 1 : n,
    query: params.length === 0 ? '' : `?${params.join('&')}`,
    filtered: filters.length > 0,
  };
}

// Realistic: a filtered search is one of a phrase whose facets were read (the broad ones, by Zipf over them): people narrow
// the searches with many results. Else the phrase of the rank drawn from Zipf over all the phrases (the broad ones first,
// lib/data.js rankedPhrases), 5% misspelt and 3% without results, unfiltered but now and then sorted. The page as a person pages,
// never past the last page of the listing (the first one when its pages are not known).
function realisticSearch(data, random, filtered) {
  const faceted = phraseFacetCount(data);
  const chosen = random() < FILTERED.realistic;
  if (faceted > 0 && (filtered ?? chosen)) {
    const i = zipfRank(faceted, random) - 1;
    const facets = phraseFacetsAt(data, i);
    const filters = realisticFilters(facets, 'search', random, true);
    return searchOf(phraseAt(data, i), filters, humanPage(random, lastPage(facets)));
  }
  const kind = pickWeighted([['phrase', 92], ['typo', 5], ['none', 3]], random);
  if (kind === 'none') {
    return searchOf(phraseWithoutResults(random), [], null);
  }
  const i = zipfRank(phraseCount(data), random) - 1;
  if (kind === 'typo') {
    return searchOf(misspell(phraseAt(data, i), random), [], null);
  }
  const facets = i < faceted ? phraseFacetsAt(data, i) : null;
  const sorted = filtered === undefined && random() < SORTED;
  return searchOf(phraseAt(data, i), sorted ? [sortOf('search', random)] : [], humanPage(random, lastPage(facets, 1)));
}

// Uniform: a phrase of the kinds of PHRASE_KINDS; FILTERED.uniform of them a phrase whose facets were read, any of them equally,
// with one to three filters (an option, a price, the available ones, a category, a sort, the page) equally likely.
function uniformSearch(data, random, filtered) {
  const faceted = phraseFacetCount(data);
  const chosen = random() < FILTERED.uniform;
  if (faceted > 0 && (filtered ?? chosen)) {
    const i = below(random, faceted);
    return searchOf(phraseAt(data, i), uniformFilters(phraseFacetsAt(data, i), 'search', random), null);
  }
  return searchOf(searchPhrase(data, random), [], null);
}

function searchOf(phrase, filters, page) {
  return visitOf(phrase, `/szukaj/${encodeURIComponent(phrase)}`, filters, page);
}

// The last page of a listing of these facets: its pages (at least one), else `unknown` (the end of the result window).
function lastPage(facets, unknown = Math.floor(RESULT_WINDOW / PER_PAGE)) {
  return facets === null ? unknown : Math.max(1, facets.pages);
}

// Realistic: no filters or sort in 1 - FILTERED of the visits (SORTED of them sorted); else FILTER_COUNT filters of the kinds of
// FILTER_KINDS the facets offer (two options of different axes at most) and SORTED a sort. `filtered` true or false decides
// instead of the model (without a sort when false).
function realisticFilters(facets, mode, random, filtered) {
  const chosen = random() < FILTERED.realistic;
  if (facets === null || !(filtered ?? chosen)) {
    return filtered === undefined && random() < SORTED ? [sortOf(mode, random)] : [];
  }
  const filters = [];
  const axes = facets === null ? [] : facets.options.map((_, i) => i);
  const kinds = FILTER_KINDS.filter(([kind]) => offers(facets, mode, kind));
  for (let count = pickWeighted(FILTER_COUNT, random); count > 0 && kinds.length > 0; count -= 1) {
    const kind = pickWeighted(kinds, random);
    if (kind === 'option') {
      const [axis, values] = facets.options[axes.splice(below(random, axes.length), 1)[0]];
      filters.push(`o=${encodeURIComponent(`${axis}:${values[zipfRank(values.length, random) - 1]}`)}`);
      if (axes.length > 0 && filters.filter((filter) => filter.startsWith('o=')).length < 2) {
        continue;
      }
    } else {
      filters.push(filterOf(facets, kind, random, false));
    }
    kinds.splice(kinds.findIndex(([name]) => name === kind), 1);
  }
  if (random() < SORTED) {
    filters.push(sortOf(mode, random));
  }
  return filters;
}

// Uniform: one to three filters of the kinds the facets offer, a sort and (on the search) the page among them, equally likely;
// an option of any axis and value, a price window anywhere in the range.
function uniformFilters(facets, mode, random) {
  const kinds = ['option', 'price', 'available', 'category', 'sort', 'page'].filter((kind) => offers(facets, mode, kind));
  const filters = [];
  for (let count = 1 + below(random, 3); count > 0 && kinds.length > 0; count -= 1) {
    const kind = kinds.splice(below(random, kinds.length), 1)[0];
    if (kind === 'option') {
      const [axis, values] = pick(facets.options, random);
      filters.push(`o=${encodeURIComponent(`${axis}:${pick(values, random)}`)}`);
    } else if (kind === 'sort') {
      const sorts = SORT_SHARES.map(([sort]) => sort);
      filters.push(`sort=${pick(mode === 'search' ? ['trafnosc', ...sorts] : sorts, random)}`);
    } else if (kind === 'page') {
      filters.push(`page=${listingPage(PER_PAGE, random, lastPage(facets)) || 2}`);
    } else {
      filters.push(filterOf(facets, kind, random, true));
    }
  }
  return filters;
}

function offers(facets, mode, kind) {
  switch (kind) {
    case 'option':
      return facets !== null && facets.options.length > 0;
    case 'price':
      return facets !== null && facets.price !== null;
    case 'available':
      return facets !== null && facets.available;
    case 'category':
      return mode === 'search' && facets !== null && facets.categories.length > 0;
    case 'page':
      return mode === 'search' && lastPage(facets) > 1;
    default:
      return true;
  }
}

function filterOf(facets, kind, random, uniform) {
  switch (kind) {
    case 'price':
      return priceFilter(facets.price, random, uniform);
    case 'available':
      return 'dostepne=1';
    default: {
      // The category of the found products (the filter of the search), the most products first.
      const { categories } = facets;
      const path = uniform ? pick(categories, random) : categories[zipfRank(categories.length, random) - 1];
      return `kategoria=${encodeURIComponent(path)}`;
    }
  }
}

// A sort other than the default of the listing, by SORT_SHARES.
function sortOf(mode, random) {
  return `sort=${pickWeighted(mode === 'category' ? SORT_SHARES.filter(([sort]) => sort !== 'nazwa') : SORT_SHARES, random)}`;
}

// A price window of a listing whose prices are [low, high] (whole zloty). Realistic: a person types round amounts: both ends
// (50%), only the highest price (35%) or only the lowest (15%), each end drawn evenly on the scale of the logarithm between the
// lowest and the highest price (prices of a catalog spread over orders of magnitude) and rounded to two significant digits
// (1234 becomes 1200, 87 stays 87, 7.4 becomes 7). Uniform: both ends evenly between the lowest and the highest price.
function priceFilter([low, high], random, uniform) {
  if (uniform) {
    const [from, to] = uniformPriceWindow([low, high], random);
    return `cena-od=${from}&cena-do=${to}`;
  }
  const amount = () => roundPrice(Math.exp(Math.log(Math.max(1, low)) + random() * (Math.log(Math.max(1, high)) - Math.log(Math.max(1, low)))));
  const form = pickWeighted([['both', 50], ['to', 35], ['from', 15]], random);
  if (form === 'to') {
    return `cena-do=${amount()}`;
  }
  if (form === 'from') {
    return `cena-od=${amount()}`;
  }
  const [a, b] = [amount(), amount()].sort((x, y) => x - y);
  return a === b ? `cena-do=${b}` : `cena-od=${a}&cena-do=${b}`;
}

// A window [from, to] of whole zloty with both ends evenly between low and high (the uniform mix; shop.js for the API too).
export function uniformPriceWindow([low, high], random) {
  const a = low + below(random, high - low + 1);
  const b = low + below(random, high - low + 1);
  return [Math.min(a, b), Math.max(a, b)];
}

// The amount rounded as a person types it: two significant digits, whole zloty, at least 1.
export function roundPrice(amount) {
  if (amount < 10) {
    return Math.max(1, Math.round(amount));
  }
  const unit = 10 ** (Math.floor(Math.log10(amount)) - 1);
  return Math.round(amount / unit) * unit;
}

// The page a person opens: the first one 80%, the second 10%, the third to the fifth 7%, the sixth to the twentieth 3% (null
// for the first one), never past `last`: a page past it is the first one (a person sees no link to it). The pages deep in the
// results are asked for by the crawlers.
function humanPage(random, last) {
  const where = pickWeighted([['first', 80], ['second', 10], ['near', 7], ['far', 3]], random);
  const page = where === 'first' ? 1 : where === 'second' ? 2 : where === 'near' ? 3 + below(random, 3) : 6 + below(random, 15);
  return page === 1 || page > last ? null : page;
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

// The page of a listing of the uniform mix: mostly the first, sometimes the next few, one in ten deep in the results (from the
// 20th to `last`, the end of the result window when not given). Null for the first page, which the address leaves out.
export function listingPage(perPage, random, last = Math.floor(RESULT_WINDOW / perPage)) {
  const where = pickWeighted([['first', 70], ['next', 20], ['deep', 10]], random);
  if (where === 'first' || last < 2) {
    return null;
  }
  if (where === 'next' || last < 20) {
    return 2 + below(random, Math.min(4, last - 1));
  }
  return 20 + below(random, last - 19);
}
