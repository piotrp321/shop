import { apiGetAll } from './http.js';
import { RESULT_WINDOW } from './write-state.js';

// The facets of the listings the visitors filter (lib/mix.js): what the store offers to narrow a search of a phrase or the
// listing of a category to, as the API counts it for that listing (GET /api/v1/product-facets, with the pages from
// GET /api/v1/products). Read once before the
// traffic (load/pool.js into the file of the pool, or the setup without one), so the filters of a run are those of the listing
// and the run asks for nothing to choose them.
//
// One listing, short: { pages, price, available, options, categories }
//   pages        the pages of 24 the store can show (the search reads only the first RESULT_WINDOW results)
//   price        [lowest, highest] price in whole zloty of what can be bought now, or null
//   available    whether some product can be bought now (the filter `dostepne`)
//   options      [[axis, [value, ...]], ...]: the values of an axis, the most products first, at most VALUES
//   categories   the paths of the categories of the found products, the most products first, at most CATEGORIES (the filter
//                `kategoria` of the search; the listing of a category has none)

export const PER_PAGE = 24;
const VALUES = 10;
const CATEGORIES = 10;

// listing: { pageCount, facets } (the pages of the list and the answer of the facets).
export function shortFacets(listing) {
  const facets = listing.facets || {};
  const readable = Math.min(listing.pageCount || 0, RESULT_WINDOW);
  const price = facets.price ? [Math.floor(facets.price.min / 100), Math.ceil(facets.price.max / 100)] : null;
  return {
    pages: Math.ceil(readable / PER_PAGE),
    price: price !== null && price[1] > price[0] ? price : null,
    available: (facets.availableCount || 0) > 0,
    options: (facets.options || [])
      .map((axis) => [axis.axis, axis.values.filter((value) => value.count > 0).slice(0, VALUES).map((value) => value.value)])
      .filter(([, values]) => values.length > 0),
    categories: [...(facets.categories || [])].filter((category) => category.count > 0)
      .sort((a, b) => b.count - a.count || (a.path < b.path ? -1 : a.path > b.path ? 1 : 0))
      .slice(0, CATEGORIES)
      .map((category) => category.path),
  };
}

// The facets of the search of every phrase and of the listing of every category (ids), in their order. perPage=1: one product
// is enough for the counts, and the address is not one the store asks for, so it warms no page of the store.
export function readFacets(phrases, categoryIds) {
  const filters = [...phrases.map((phrase) => `q=${encodeURIComponent(phrase)}`), ...categoryIds.map((id) => `category=${id}`)];
  const answers = apiGetAll([...filters.map((filter) => `/api/v1/products?${filter}&perPage=1`), ...filters.map((filter) => `/api/v1/product-facets?${filter}`)]);
  const all = filters.map((_, i) => shortFacets({ pageCount: answers[i].pageCount, facets: answers[filters.length + i] }));
  return { phrases: all.slice(0, phrases.length), categories: all.slice(phrases.length) };
}
