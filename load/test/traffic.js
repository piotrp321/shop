// The test of the draws and of the models of the traffic (load/lib/random.js, load/lib/mix.js, the pool of load/lib/data.js; make
// load-logic, load/test/traffic.sh): the seeded generators repeat, the Zipf sampler follows its distribution, the pool is the same
// for the same seed whatever reads it, the realistic model has a head and a tail and the uniform one has none, and a pool that does
// not stand for the catalog is refused. Runs once per model (TRAFFIC); with POOL_FILE the pool comes from that file. No network;
// any failed check fails the run (exit 99).
import { check } from 'k6';
import exec from 'k6/execution';
import { categoryFacets, phraseAt, phraseFacetCount, phraseFacetsAt, poolSize, productAt, rankedPhrases, readPagePool } from '../lib/data.js';
import { shortFacets } from '../lib/facets.js';
import { productSlugOf } from '../lib/sitemap.js';
import { BOT_SHARE, categoryVisit, checkPool, productPath, REALISTIC_POOL, roundPrice, searchVisit, TRAFFIC, ZIPF_S } from '../lib/mix.js';
import { iterationRandom, iterationSeeded, RUN_SEED, seeded, shuffled, Zipf } from '../lib/random.js';

export const options = {
  scenarios: { logic: { executor: 'per-vu-iterations', vus: 1, iterations: 1, maxDuration: '60s' } },
  thresholds: { checks: ['rate==1'] },
};

function verify(cases) {
  const safe = {};
  for (const [name, predicate] of Object.entries(cases)) {
    safe[`${TRAFFIC}: ${name}`] = () => {
      try {
        return predicate() === true;
      } catch (error) {
        console.error(`${name}: ${error.message}`);
        return false;
      }
    };
  }
  check(null, safe);
}

const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const draws = (random, count) => Array.from({ length: count }, () => random());

function throws(fn, fragment) {
  try {
    fn();
  } catch (error) {
    return String(error.message).includes(fragment);
  }
  return false;
}

// The share of every value among `count` draws of `draw`.
function shares(draw, count) {
  const seen = new Map();
  for (let i = 0; i < count; i += 1) {
    const value = draw(i);
    seen.set(value, (seen.get(value) || 0) + 1);
  }
  return new Map([...seen.entries()].map(([value, n]) => [value, n / count]));
}

function zipfShare(n, s, k) {
  let sum = 0;
  for (let i = 1; i <= n; i += 1) {
    sum += 1 / i ** s;
  }
  return 1 / k ** s / sum;
}

// A sitemap of 20 chunks of 500 products (path /p<id>-c<chunk>-p<n>), the last one shorter.
const CHUNKS = Array.from({ length: 20 }, (_, c) => `key${c}`);
const productsOf = (key) => {
  const c = Number(key.slice(3));
  return Array.from({ length: c === 19 ? 120 : 500 }, (_, n) => `/p${c * 500 + n + 1}-c${c}-p${n}`);
};
const keysOf = () => CHUNKS;
const chunkOf = (path) => productSlugOf(path).split('-')[0];

// The data a script gets from the setup, with the pool of the file when POOL_FILE is given.
const pool = readPagePool(9620, 50, keysOf, productsOf);
// The facets of two listings (lib/facets.js), the same as in the file of load/test/traffic.sh: a big one and one of two pages
// with nothing to filter. The categories and the first two phrases have them (r1 has none).
const BIG = { pages: 416, price: [10, 2000], available: true, options: [['Kolor', ['czarny', 'biały', 'czerwony']], ['Rozmiar', ['40', '41', '42']]], categories: ['r0/m0/l0', 'r0/m0/l1'] };
const SMALL = { pages: 2, price: null, available: false, options: [], categories: [] };
const levels = [
  [{ id: 'r0', path: 'r0', facets: 0 }, { id: 'r1', path: 'r1' }],
  [{ id: 'm0', path: 'r0/m0', facets: 1 }],
  Array.from({ length: 40 }, (_, i) => ({ id: `l${i}`, path: `r0/m0/l${i}`, facets: 0 })),
];
const data = {
  products: pool.products,
  phrases: rankedPhrases(['buty zimowe', 'buty letnie', 'kurtka zimowa', 'buty sportowe', 'czapka'], 100),
  pool: { size: pool.products.length, catalog: pool.catalog, complete: pool.complete },
  categoryLevels: levels,
  phraseFacets: [BIG, SMALL],
  categoryFacets: [BIG, SMALL],
};
if (__ENV.POOL_FILE) {
  data.products = [];
  data.phrases = [];
  data.pool = { size: poolSize(data), catalog: poolSize(data), complete: true };
}
// The file of load/test/traffic.sh: the paths /p1-s0../p9620-s9619 and the phrases buty, kurtka, czapka.
const fromFile = () => poolSize(data) === 9620 && productAt(data, 0) === '/p1-s0' && productAt(data, 9619) === '/p9620-s9619' && phraseAt(data, 0) === 'buty';

const N = 20000;
// The draws of the iteration i of a scenario: what newContext gives the iteration of that number (lib/random.js).
const iteration = (i) => iterationSeeded('iteration', 'browse', i);

export default function () {
  verify({
    'a generator repeats its draws for the same seed and parts': () => same(draws(seeded('a', 1), 50), draws(seeded('a', 1), 50)),
    'other parts give other draws': () => !same(draws(seeded('a', 1), 50), draws(seeded('a', 2), 50)),
    'the draws are in [0, 1)': () => draws(seeded('b'), 10000).every((x) => x >= 0 && x < 1),
    'the generator of an iteration is that of its scenario and number': () =>
      same(draws(iterationRandom(), 20), draws(iterationSeeded('iteration', exec.scenario.name, exec.scenario.iterationInTest), 20)),
    'RUN_SEED 0 leaves the draws of the iteration as the seed of the store gave them, another RUN_SEED changes them': () =>
      same(draws(iterationSeeded('i', 1), 20), draws(seeded('i', 1), 20)) === (RUN_SEED === 0),
    'the draws of the setup do not depend on RUN_SEED': () => same(draws(seeded('setup', 'pool'), 20), draws(seeded('setup', 'pool'), 20)),
    'a shuffle keeps every item': () => same(shuffled([1, 2, 3, 4, 5], seeded('c')).sort(), [1, 2, 3, 4, 5]),
  });

  verify({
    'Zipf of 10 with s=1 follows 1/k (within 1 point)': () => {
      const random = seeded('zipf', 1);
      const zipf = new Zipf(10, 1);
      const seen = shares(() => zipf.sample(random), 100000);
      return [1, 2, 3, 5, 10].every((k) => Math.abs((seen.get(k) || 0) - zipfShare(10, 1, k)) < 0.01);
    },
    'Zipf of 1000 with s=0.8 follows 1/k^0.8 at the head': () => {
      const random = seeded('zipf', 2);
      const zipf = new Zipf(1000, 0.8);
      const seen = shares(() => zipf.sample(random), 100000);
      return [1, 2, 10].every((k) => Math.abs((seen.get(k) || 0) - zipfShare(1000, 0.8, k)) < 0.005);
    },
    'Zipf of 10 million stays in 1..n': () => {
      const random = seeded('zipf', 3);
      const zipf = new Zipf(10000000, ZIPF_S);
      return draws(() => zipf.sample(random), 10000).every((k) => Number.isInteger(k) && k >= 1 && k <= 10000000);
    },
    'Zipf refuses n below 1 and s of 0': () => throws(() => new Zipf(0, 1), 'n >= 1') && throws(() => new Zipf(10, 0), 's > 0'),
  });

  verify({
    'the same seed and sitemap give the same pool (the warm-up asks for what the measurement does)': () =>
      same(readPagePool(9620, 50, keysOf, productsOf), pool),
    'a pool of the whole sitemap is complete and counts the catalog exactly': () => pool.complete && pool.catalog === 9620 && new Set(pool.products).size === 9620,
    'a pool of a few chunks takes an equal share of each and estimates the catalog': () => {
      const part = readPagePool(1000, 5, keysOf, productsOf);
      const chunks = new Set(part.products.map((path) => chunkOf(path)));
      return part.products.length === 1000 && !part.complete && part.catalog === 20 * 500 && chunks.size === 5;
    },
    'a smaller pool of the whole sitemap is not complete': () => !readPagePool(5000, 50, keysOf, productsOf).complete,
    'the phrases most names share come first': () => same(rankedPhrases(['buty zimowe', 'buty letnie', 'kurtka zimowa'], 3), ['buty', 'buty letnie', 'buty zimowe']),
    'a measurement refuses a small pool of a big catalog': () =>
      TRAFFIC === 'uniform'
        ? !throws(() => checkPool({ pool: { size: 10, catalog: 10000000, complete: false } }), 'POOL_FILE')
        : throws(() => checkPool({ pool: { size: 10, catalog: 10000000, complete: false } }), 'POOL_FILE'),
    'the pool of POOL_FILE replaces the one of the setup': () => (__ENV.POOL_FILE ? fromFile() : !fromFile()),
    'a measurement takes a pool of the whole catalog or of a million': () => {
      checkPool({ pool: { size: 9620, catalog: 9620, complete: true } });
      checkPool({ pool: { size: REALISTIC_POOL, catalog: 10000000, complete: false } });
      return true;
    },
  });

  // The worst case of a generator: the products of a chunk are one category (c<chunk>) made one after another (p<n>, the order of
  // generation). The rank of popularity (the place in the pool) must depend on neither, or the popular products would be a
  // hotspot of one category or of the first products made.
  const indexOf = (path) => Number(productSlugOf(path).split('-p')[1]);
  const head = pool.products.slice(0, 962);
  const headChunks = shares((i) => chunkOf(head[i]), head.length);
  const catalogShare = (chunk) => (chunk === 'c19' ? 120 : 500) / 9620;
  const fullChunks = head.filter((path) => chunkOf(path) !== 'c19');
  const meanIndex = fullChunks.reduce((sum, path) => sum + indexOf(path), 0) / fullChunks.length;
  verify({
    'the top tenth of the ranks comes from every category in proportion to its size': () =>
      headChunks.size === 20 && [...headChunks.entries()].every(([chunk, share]) => share > catalogShare(chunk) / 2 && share < catalogShare(chunk) * 2),
    'the top tenth of the ranks does not favour the first products made': () => Math.abs(meanIndex - 249.5) < 25,
  });
  if (TRAFFIC === 'realistic' && !__ENV.POOL_FILE) {
    // The visits of the products by category: the head of Zipf adds the share of a few products to their categories, nothing more.
    const visits = shares((i) => chunkOf(productPath(data, iteration(i))), N);
    verify({
      'no category gets more than three times its share of the product visits': () =>
        visits.size === 20 && [...visits.entries()].every(([chunk, share]) => share > catalogShare(chunk) / 3 && share < catalogShare(chunk) * 3),
    });
  }

  // The products of N iterations of the scenario browse, by the place of the path in the pool.
  const size = poolSize(data);
  const place = new Map(Array.from({ length: size }, (_, i) => [productAt(data, i), i]));
  const products = shares((i) => place.get(productPath(data, iteration(i))), N);
  const top = (fraction) => [...products.entries()].filter(([i]) => i < size * fraction).reduce((sum, [, share]) => sum + share, 0);
  verify({
    'every product drawn is in the pool': () => [...products.keys()].every((i) => i !== undefined && i >= 0 && i < size),
    'the iterations of the same number draw the same products': () =>
      same(Array.from({ length: 200 }, (_, i) => productPath(data, iteration(i))), Array.from({ length: 200 }, (_, i) => productPath(data, iteration(i)))),
  });
  if (TRAFFIC === 'realistic') {
    // Zipf over the pool of the whole catalog (complete), crawlers evenly: the first product gets its Zipf share and a crawler's.
    const expected = (1 - BOT_SHARE) * zipfShare(size, ZIPF_S, 1) + BOT_SHARE / size;
    verify({
      'the most popular product gets its share of Zipf and of the crawlers': () => Math.abs((products.get(0) || 0) - expected) < 0.01,
      'the top 1% of the pool gets far more than 1% of the visits': () => top(0.01) > 0.15,
      'the tail is visited too': () => [...products.keys()].some((i) => i > size / 2),
    });
  } else {
    verify({
      'the top 1% of the pool gets about 1% of the visits': () => Math.abs(top(0.01) - 0.01) < 0.01,
      'the first half of the pool gets about half of the visits': () => Math.abs(top(0.5) - 0.5) < 0.03,
    });
  }

  // The listings of the categories and of the search: their filters, sorts and pages.
  const categories = Array.from({ length: N }, (_, i) => ({ ...categoryVisit(data, iteration(i)), facets: null }));
  for (const visit of categories) {
    const category = levels.flat().find((node) => node.path === visit.listing);
    visit.facets = category === undefined ? undefined : categoryFacets(data, category);
  }
  const searches = Array.from({ length: N }, (_, i) => searchVisit(data, iteration(i)));
  for (const visit of searches) {
    const place = Array.from({ length: phraseFacetCount(data) }, (_, k) => phraseAt(data, k)).indexOf(visit.listing);
    visit.facets = place < 0 ? null : phraseFacetsAt(data, place);
  }
  const listings = [...categories.map((visit) => ({ ...visit, mode: 'category' })), ...searches.map((visit) => ({ ...visit, mode: 'search' }))];
  const filteredShare = (visits) => visits.filter((visit) => visit.filtered).length / visits.length;
  const facetedCategories = categories.filter((visit) => visit.facets !== null);
  const pagesOf = (visits) => visits.map((visit) => visit.page);
  verify({
    'every category drawn is in the tree': () => categories.every((visit) => visit.facets !== undefined),
    'every address of the search has a phrase and no q or page parameter': () =>
      searches.every((visit) => visit.path.startsWith('/szukaj/') && visit.listing !== '' && !/[?&](q|page)=/.test(visit.query)),
    'the page of a listing is the last part of its path, from the second page on': () =>
      listings.every((visit) => (visit.page === 1 ? !visit.path.endsWith('/1') : visit.path.endsWith(`/${visit.page}`))),
    'every filter is a value the facets of its listing offer': () => listings.every((visit) => offered(visit)),
    'no listing asks for a page past its last one': () => listings.every((visit) => pagesOf([visit])[0] <= lastOf(visit.facets)),
    // The uniform search takes the page for one of its filters.
    'filtered means a filter or a sort in the query': () =>
      listings.every((visit) => visit.filtered === (visit.query !== '' || (TRAFFIC === 'uniform' && visit.mode === 'search' && visit.page > 1))),
    'the iterations of the same number ask for the same listings': () =>
      same(Array.from({ length: 200 }, (_, i) => [categoryVisit(data, iteration(i)), searchVisit(data, iteration(i))]), Array.from({ length: 200 }, (_, i) => [categoryVisit(data, iteration(i)), searchVisit(data, iteration(i))])),
    'the facets read are made short': () =>
      same(shortFacets({ pageCount: 49, facets: { price: { min: 1050, max: 99901 }, availableCount: 3, options: [{ axis: 'Kolor', values: [{ value: 'czarny', count: 5 }, { value: 'zielony', count: 0 }] }], categories: [{ path: 'a', count: 1 }, { path: 'b', count: 7 }] } }),
        { pages: 3, price: [10, 1000], available: true, options: [['Kolor', ['czarny']]], categories: ['b', 'a'] }),
    // A leaf has the big facets; of the two faceted phrases only the first offers filters.
    'a listing made to filter is filtered, one made not to is not (load/smoke.js)': () => {
      const leaf = { ...data, categoryLevels: [[], [], [levels[2][0]]] };
      const categoriesOf = (filter) => Array.from({ length: 200 }, (_, i) => categoryVisit(leaf, iteration(i), filter));
      const searchesOf = (filter) => Array.from({ length: 200 }, (_, i) => searchVisit(data, iteration(i), filter));
      return categoriesOf(true).every((visit) => visit.filtered) && filteredShare(searchesOf(true)) > 0.5 &&
        [...categoriesOf(false), ...searchesOf(false)].every((visit) => !visit.filtered);
    },
    'a price is typed with two significant digits': () => same([7.4, 87, 1234, 1270, 99999].map(roundPrice), [7, 87, 1200, 1300, 100000]),
  });
  if (TRAFFIC === 'realistic') {
    // A person: page 1 80%, never past the last page (a page past it is the first); a crawler: any page of the listing.
    const deep = pagesOf(categories).filter((page) => page > 20).length / N;
    // The filters of the filtered listings, a price window (one or both ends) one filter.
    const filters = listings.filter((visit) => visit.filtered).map((visit) => {
      const list = paramsOf(visit.query).filter(([key]) => key !== 'sort');
      return list.filter(([key]) => key !== 'cena-od' || !list.some(([other]) => other === 'cena-do'));
    });
    const prices = new Set(listings.flatMap((visit) => paramsOf(visit.query).filter(([key]) => key.startsWith('cena-')).map(([, value]) => value)));
    const sorts = listings.flatMap((visit) => paramsOf(visit.query).filter(([key]) => key === 'sort').map(([, value]) => `${visit.mode}:${value}`));
    const leaves = shares((i) => categories[i].listing, N);
    verify({
      // 42 of the 43 categories have 416 pages, r0/m0 two.
      'the deep pages of the categories are the crawlers': () => Math.abs(deep - BOT_SHARE * (42 / 43) * (396 / 416)) < 0.02,
      'the leaf of rank 1 is visited more than the leaf of rank 40': () => (leaves.get('r0/m0/l0') || 0) > 5 * (leaves.get('r0/m0/l39') || 0),
      // 15% of the people filter, 5% of the rest sort; the crawlers (about 40% of the visits of these categories) do neither.
      'a few of the listings of the categories are filtered or sorted': () => {
        const share = filteredShare(facetedCategories.filter((visit) => visit.facets.pages === BIG.pages));
        return share > 0.07 && share < 0.2;
      },
      'a few of the searches are filtered or sorted': () => filteredShare(searches) > 0.08 && filteredShare(searches) < 0.25,
      'a filtered listing combines one to three filters, now and then two options of different axes': () =>
        filters.every((list) => list.length <= 3) &&
        filters.some((list) => list.length >= 2) &&
        filters.some((list) => list.filter(([key]) => key === 'o').length === 2) &&
        filters.every((list) => new Set(list.filter(([key]) => key === 'o').map(([, value]) => value.split(':')[0])).size === list.filter(([key]) => key === 'o').length),
      'the price windows are many': () => prices.size > 50,
      'every sort besides the default of its listing is asked for, the relevance never': () =>
        ['cena-rosnaco', 'cena-malejaco', 'najnowsze'].every((sort) => sorts.includes(`category:${sort}`) && sorts.includes(`search:${sort}`)) &&
        sorts.includes('search:nazwa') && !sorts.includes('category:nazwa') && !sorts.some((sort) => sort.endsWith(':trafnosc')),
      'the category of the search is a filter too': () => listings.some((visit) => visit.mode === 'search' && visit.query.includes('kategoria=')),
      'some searches find nothing, as people type them': () => {
        const none = searches.filter((visit) => /^[bcdfghjklmnpqrstvwxz]{7}$/.test(visit.listing)).length / N;
        return Math.abs(none - 0.85 * 0.03) < 0.01;
      },
      'the broadest phrase is the most asked for': () => {
        const phrases = shares((i) => searches[i].listing, N);
        return (phrases.get(phraseAt(data, 0)) || 0) === Math.max(...phrases.values());
      },
    });
  } else {
    const pages = pagesOf(categories);
    verify({
      'the first page is 70% of the listings of the categories': () => Math.abs(pages.filter((page) => page === 1).length / N - 0.7) < 0.03,
      'a tenth of the listings of the big categories is deep': () => {
        const big = categories.filter((visit) => visit.facets === null || visit.facets.pages === 416);
        return Math.abs(pagesOf(big).filter((page) => page >= 20).length / big.length - 0.1) < 0.02;
      },
      'half of the listings are filtered': () => Math.abs(filteredShare(categories) - 0.5) < 0.02 && Math.abs(filteredShare(searches) - 0.5) < 0.03,
    });
  }
}

// The parameters of a query, decoded: [[key, value], ...].
function paramsOf(query) {
  return query.replace(/^\?/, '').split('&').filter((pair) => pair !== '').map((pair) => {
    const at = pair.indexOf('=');
    return [pair.slice(0, at), decodeURIComponent(pair.slice(at + 1))];
  });
}

const lastOf = (facets) => (facets === null || facets === undefined ? 416 : Math.max(1, facets.pages));

// Whether every filter of the visit is one its facets offer: an option of an axis, a price inside the range, the available ones
// when some are, a category of the found products (the search only), a sort of the store (the relevance only with a phrase).
function offered(visit) {
  const { facets } = visit;
  return paramsOf(visit.query).every(([key, value]) => {
    switch (key) {
      case 'o': {
        const at = value.indexOf(':');
        return facets !== null && facets.options.some(([axis, values]) => axis === value.slice(0, at) && values.includes(value.slice(at + 1)));
      }
      case 'cena-od':
      case 'cena-do': {
        const amount = Number(value);
        return facets !== null && facets.price !== null && Number.isInteger(amount) && amount >= roundPrice(facets.price[0]) * 0.95 && amount <= roundPrice(facets.price[1]) * 1.05;
      }
      case 'dostepne':
        return value === '1' && facets !== null && facets.available;
      case 'kategoria':
        return visit.mode === 'search' && facets.categories.includes(value);
      case 'sort':
        return ['nazwa', 'cena-rosnaco', 'cena-malejaco', 'najnowsze'].includes(value) || (value === 'trafnosc' && visit.mode === 'search');
      default:
        return false;
    }
  });
}
