// The variant query of the writes scenario (docs/features/search/spec.md, "Weryfikacja wydajności (PERF-2 etap B)"): GET
// /api/v1/products of the API itself (not Varnish) with the main category of the product, the value of every axis of the variant
// (`option=<axis>:<value>`) and priceMin = priceMax = the price, read page by page to the last one. The product is in the results if
// and only if this variant is purchasable at that price in the index: the conditions hold for one variant, the price range
// counts only purchasable variants and the values of the axes are unique in a product.
import http from 'k6/http';
import { apiParams, apiUrl } from './admin.js';
import { RESULT_WINDOW } from './write-state.js';

const PER_PAGE = 48;

function path(variant, price, page) {
  const options = variant.options.map(([axis, value]) => `&option=${encodeURIComponent(`${axis}:${value}`)}`).join('');
  return `/api/v1/products?category=${variant.categoryId}${options}&priceMin=${price}&priceMax=${price}&perPage=${PER_PAGE}&page=${page}`;
}

// A cache between k6 and the API would answer an old state: Varnish sets X-Cache and Age, Cloudflare Cf-Cache-Status.
function cachedBy(res) {
  const status = res.headers['Cf-Cache-Status'];
  if (res.headers['X-Cache'] !== undefined) {
    return `X-Cache ${res.headers['X-Cache']}`;
  }
  if (Number(res.headers.Age || 0) > 0) {
    return `Age ${res.headers.Age}`;
  }
  if (status !== undefined && ['HIT', 'STALE', 'UPDATING', 'REVALIDATED'].includes(status)) {
    return `Cf-Cache-Status ${status}`;
  }
  return null;
}

// The result of one page: an error (status, cache) or the page.
function readPage(res) {
  if (res.status !== 200) {
    return { error: `GET /api/v1/products answered ${res.status}${res.status === 0 ? ` (${res.error})` : ''}` };
  }
  const cache = cachedBy(res);
  if (cache !== null) {
    return { error: `the variant query went through a cache (${cache}): API_URL must reach the API itself, not Varnish or a CDN`, cached: true };
  }
  const body = res.json();
  return { total: body.total, pageCount: body.pageCount, ids: body.items.map((item) => item.id) };
}

// {found, total, beyondWindow} or {error}: whether the product of the variant is in the results at that price. Not found while
// the total is above the window is beyondWindow: the product may be past the pages that can be read.
function result(found, total) {
  return { found, total, beyondWindow: !found && total > RESULT_WINDOW };
}

// The variant query of each {variant, price, totalOnly} at once (http.batch, the options `batch` and `batchPerHost`): the results in
// order. totalOnly reads the first page alone, for {total} (found is then whether the product is on that page): enough where only
// the total counts, and a query whose product is not in the results is not read to its last page.
export function findAll(queries) {
  const results = new Array(queries.length);
  let pending = queries.map((query, i) => ({ variant: query.variant, price: query.price, totalOnly: query.totalOnly === true, i, page: 1 }));
  while (pending.length > 0) {
    const responses = http.batch(pending.map((query) => ['GET', `${apiUrl}${path(query.variant, query.price, query.page)}`, null, apiParams('variant_query')]));
    const next = [];
    pending.forEach((query, k) => {
      const read = readPage(responses[k]);
      if (read.error) {
        results[query.i] = read;
      } else if (read.ids.includes(query.variant.productId)) {
        results[query.i] = result(true, read.total);
      } else if (query.totalOnly || query.page >= read.pageCount) {
        results[query.i] = result(false, read.total);
      } else {
        next.push({ ...query, page: query.page + 1 });
      }
    });
    pending = next;
  }
  return results;
}

export function findSync(variant, price) {
  return findAll([{ variant, price }])[0];
}

export async function find(variant, price) {
  for (let page = 1; ; page += 1) {
    const read = readPage(await http.asyncRequest('GET', `${apiUrl}${path(variant, price, page)}`, null, apiParams('variant_query')));
    if (read.error) {
      return read;
    }
    if (read.ids.includes(variant.productId)) {
      return result(true, read.total);
    }
    if (page >= read.pageCount) {
      return result(false, read.total);
    }
  }
}
