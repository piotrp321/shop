// The test of the draws and of the models of the traffic (load/lib/random.js, load/lib/mix.js, the pool of load/lib/data.js; make
// load-logic, load/test/traffic.sh): the seeded generators repeat, the Zipf sampler follows its distribution, the pool is the same
// for the same seed whatever reads it, the realistic model has a head and a tail and the uniform one has none, and a pool that does
// not stand for the catalog is refused. Runs once per model (TRAFFIC); with POOL_FILE the pool comes from that file. No network;
// any failed check fails the run (exit 99).
import { check } from 'k6';
import exec from 'k6/execution';
import { phraseAt, poolSize, rankedPhrases, readPagePool, slugAt } from '../lib/data.js';
import { BOT_SHARE, categoryVisit, checkPool, productSlug, REALISTIC_POOL, searchFiltered, searchQuery, TRAFFIC, ZIPF_S } from '../lib/mix.js';
import { iterationRandom, seeded, shuffled, Zipf } from '../lib/random.js';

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

// A sitemap of 20 chunks of 500 products (slug c<chunk>-p<n>), the last one shorter.
const CHUNKS = Array.from({ length: 20 }, (_, c) => `key${c}`);
const slugsOf = (key) => {
  const c = Number(key.slice(3));
  return Array.from({ length: c === 19 ? 120 : 500 }, (_, n) => `c${c}-p${n}`);
};
const keysOf = () => CHUNKS;

// The data a script gets from the setup, with the pool of the file when POOL_FILE is given.
const pool = readPagePool(9620, 50, keysOf, slugsOf);
const levels = [[{ id: 'r0', path: 'r0' }, { id: 'r1', path: 'r1' }], [{ id: 'm0', path: 'r0/m0' }], Array.from({ length: 40 }, (_, i) => ({ id: `l${i}`, path: `r0/m0/l${i}` }))];
const data = {
  slugs: pool.slugs,
  phrases: rankedPhrases(['buty zimowe', 'buty letnie', 'kurtka zimowa', 'buty sportowe', 'czapka'], 100),
  pool: { size: pool.slugs.length, catalog: pool.catalog, complete: pool.complete },
  categoryLevels: levels,
  options: ['kolor:czarny', 'kolor:biały', 'rozmiar:42'],
  prices: [[10, 20], [10, 50]],
};
if (__ENV.POOL_FILE) {
  data.slugs = [];
  data.phrases = [];
  data.pool = { size: poolSize(data), catalog: poolSize(data), complete: true };
}
// The file of load/test/traffic.sh: the slugs s0..s9619 and the phrases buty, kurtka, czapka.
const fromFile = () => poolSize(data) === 9620 && slugAt(data, 0) === 's0' && slugAt(data, 9619) === 's9619' && phraseAt(data, 0) === 'buty';

const N = 20000;
// The draws of the iteration i of a scenario: what newContext gives the iteration of that number (lib/random.js).
const iteration = (i) => seeded('iteration', 'browse', i);

export default function () {
  verify({
    'a generator repeats its draws for the same seed and parts': () => same(draws(seeded('a', 1), 50), draws(seeded('a', 1), 50)),
    'other parts give other draws': () => !same(draws(seeded('a', 1), 50), draws(seeded('a', 2), 50)),
    'the draws are in [0, 1)': () => draws(seeded('b'), 10000).every((x) => x >= 0 && x < 1),
    'the generator of an iteration is that of its scenario and number': () =>
      same(draws(iterationRandom(), 20), draws(seeded('iteration', exec.scenario.name, exec.scenario.iterationInTest), 20)),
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
      same(readPagePool(9620, 50, keysOf, slugsOf), pool),
    'a pool of the whole sitemap is complete and counts the catalog exactly': () => pool.complete && pool.catalog === 9620 && new Set(pool.slugs).size === 9620,
    'a pool of a few chunks takes an equal share of each and estimates the catalog': () => {
      const part = readPagePool(1000, 5, keysOf, slugsOf);
      const chunks = new Set(part.slugs.map((slug) => slug.split('-')[0]));
      return part.slugs.length === 1000 && !part.complete && part.catalog === 20 * 500 && chunks.size === 5;
    },
    'a smaller pool of the whole sitemap is not complete': () => !readPagePool(5000, 50, keysOf, slugsOf).complete,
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
  const chunkOf = (slug) => slug.split('-')[0];
  const indexOf = (slug) => Number(slug.split('-p')[1]);
  const head = pool.slugs.slice(0, 962);
  const headChunks = shares((i) => chunkOf(head[i]), head.length);
  const catalogShare = (chunk) => (chunk === 'c19' ? 120 : 500) / 9620;
  const fullChunks = head.filter((slug) => chunkOf(slug) !== 'c19');
  const meanIndex = fullChunks.reduce((sum, slug) => sum + indexOf(slug), 0) / fullChunks.length;
  verify({
    'the top tenth of the ranks comes from every category in proportion to its size': () =>
      headChunks.size === 20 && [...headChunks.entries()].every(([chunk, share]) => share > catalogShare(chunk) / 2 && share < catalogShare(chunk) * 2),
    'the top tenth of the ranks does not favour the first products made': () => Math.abs(meanIndex - 249.5) < 25,
  });
  if (TRAFFIC === 'realistic' && !__ENV.POOL_FILE) {
    // The visits of the products by category: the head of Zipf adds the share of a few products to their categories, nothing more.
    const visits = shares((i) => chunkOf(productSlug(data, iteration(i))), N);
    verify({
      'no category gets more than three times its share of the product visits': () =>
        visits.size === 20 && [...visits.entries()].every(([chunk, share]) => share > catalogShare(chunk) / 3 && share < catalogShare(chunk) * 3),
    });
  }

  // The products of N iterations of the scenario browse, by the place of the slug in the pool.
  const size = poolSize(data);
  const place = new Map(Array.from({ length: size }, (_, i) => [slugAt(data, i), i]));
  const products = shares((i) => place.get(productSlug(data, iteration(i))), N);
  const top = (fraction) => [...products.entries()].filter(([i]) => i < size * fraction).reduce((sum, [, share]) => sum + share, 0);
  verify({
    'every product drawn is in the pool': () => [...products.keys()].every((i) => i !== undefined && i >= 0 && i < size),
    'the iterations of the same number draw the same products': () =>
      same(Array.from({ length: 200 }, (_, i) => productSlug(data, iteration(i))), Array.from({ length: 200 }, (_, i) => productSlug(data, iteration(i)))),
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

  const visits = Array.from({ length: N }, (_, i) => categoryVisit(data, iteration(i)));
  const firstPages = visits.filter((visit) => visit.page === null).length / N;
  const deep = visits.filter((visit) => visit.page !== null && visit.page > 20).length / N;
  const leaves = shares((i) => visits[i].path, N);
  verify({
    'every category drawn is in the tree': () => [...leaves.keys()].every((path) => levels.flat().some((node) => node.path === path)),
  });
  if (TRAFFIC === 'realistic') {
    // People: page 1 80%; crawlers: any of the 416 pages.
    const expectedFirst = (1 - BOT_SHARE) * 0.8 + BOT_SHARE / 416;
    verify({
      'most listings are the first page': () => Math.abs(firstPages - expectedFirst) < 0.02,
      'the deep pages are the crawlers': () => Math.abs(deep - BOT_SHARE * (396 / 416)) < 0.02,
      'the leaf of rank 1 is visited more than the leaf of rank 40': () => (leaves.get('r0/m0/l0') || 0) > 5 * (leaves.get('r0/m0/l39') || 0),
    });
  } else {
    verify({
      'the first page is 70% of the listings': () => Math.abs(firstPages - 0.7) < 0.02,
      'a tenth of the listings is deep': () => Math.abs(deep - 0.1) < 0.02,
    });
  }

  const filtered = Array.from({ length: N }, (_, i) => searchFiltered(iteration(i))).filter(Boolean).length / N;
  const queries = Array.from({ length: N }, (_, i) => searchQuery(data, i % 2 === 0, iteration(i)));
  const phrases = shares((i) => decodeURIComponent(queries[i].split('&')[0].slice(2)), N);
  verify({
    'every query has a phrase': () => queries.every((query) => /^q=[^&]+/.test(query)),
    'the share of the filtered searches': () => Math.abs(filtered - (TRAFFIC === 'uniform' ? 0.5 : 0.2)) < 0.02,
  });
  if (TRAFFIC === 'realistic') {
    // Every second query of the list is filtered.
    const sorted = queries.filter((query, i) => i % 2 === 0 && query.includes('&sort=')).length / (N / 2);
    verify({
      'the broadest phrase is the most asked for': () => (phrases.get(phraseAt(data, 0)) || 0) === Math.max(...phrases.values()),
      'a filtered search has one to three filters': () =>
        queries.filter((_, i) => i % 2 === 0).every((query) => {
          const count = ['&o=', '&cena-od=', '&dostepne=', '&sort='].filter((part) => query.includes(part)).length;
          return count >= 1 && count <= 3;
        }),
      'a filtered search is sorted otherwise than by relevance about once in four': () => sorted > 0.15 && sorted < 0.35 && !queries.some((query) => query.includes('sort=trafnosc')),
      'every sort the store offers besides the default is asked for': () =>
        ['nazwa', 'cena-rosnaco', 'cena-malejaco', 'najnowsze'].every((sort) => queries.some((query) => query.includes(`&sort=${sort}`))),
    });
  }
}
