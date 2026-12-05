import { number, storeHost, storeUrl, text } from './config.js';
import { apiGet, apiGetOrNull } from './http.js';
import { sitemapChunkKeys, sitemapChunkSlugs } from './sitemap.js';

const OFFERS_AT_ONCE = 48; // the most product ids of one product-offers call

// Words of the product names (4 letters or more) and the first two words of a name: the phrases of the search.
function phrasesOf(names) {
  const phrases = new Set();
  for (const name of names) {
    const words = name.toLowerCase().split(/[\s,.\-()/]+/).filter((word) => word.length >= 4);
    for (const word of words) {
      phrases.add(word);
    }
    if (words.length >= 2) {
      phrases.add(`${words[0]} ${words[1]}`);
    }
  }
  return [...phrases];
}

// Windows of the price filter (whole zloty), inside the range the API reports for the catalog.
function priceWindows(range) {
  if (!range || range.max <= range.min) {
    return [];
  }
  const zloty = (grosze) => Math.max(0, Math.round(grosze / 100));
  const span = range.max - range.min;
  return [
    [zloty(range.min), zloty(range.min + span * 0.1)],
    [zloty(range.min), zloty(range.min + span * 0.4)],
    [zloty(range.min + span * 0.05), zloty(range.min + span * 0.25)],
  ];
}

// The facets are read from the listing of this many categories (the ones that have products), not from the whole catalog.
const FACET_CATEGORIES = 3;
const FACET_ATTEMPTS = 20;

// Up to `count` items of the list, chosen at random, in random order.
function sample(list, count) {
  const rest = [...list];
  const chosen = [];
  while (chosen.length < count && rest.length > 0) {
    chosen.push(rest.splice(Math.floor(Math.random() * rest.length), 1)[0]);
  }
  return chosen;
}

function categoryNodes(nodes) {
  return nodes.flatMap((node) => [{ id: node.id, path: node.path, leaf: (node.children || []).length === 0, root: !node.path.includes('/') }, ...categoryNodes(node.children || [])]);
}

// The categories by the level of the tree, for lib/mix.js pickCategory: [roots, middle levels, leaves] of {id, path}.
function categoryLevels(nodes) {
  const strip = ({ id, path }) => ({ id, path });
  return [nodes.filter((n) => n.root).map(strip), nodes.filter((n) => !n.root && !n.leaf).map(strip), nodes.filter((n) => !n.root && n.leaf).map(strip)];
}

// The keys of the chunks of the sitemap to read the products from: the ones given in DISCOVER_CHUNKS (separated with commas;
// the keys are base64url text), else DISCOVER_CHUNK_COUNT of them chosen at random from the index of the sitemap of the store (/sitemap.xml).
function chunkKeys() {
  const given = text('DISCOVER_CHUNKS', '').split(',').map((key) => key.trim()).filter((key) => key !== '');
  if (given.length > 0) {
    return given;
  }
  return sample(sitemapChunkKeys(storeUrl, storeHost), Math.max(1, number('DISCOVER_CHUNK_COUNT', 3)));
}

// The pool of the pages of the store (the slugs of /p/<slug> and the phrases of the search). Unlike the products of the cart and
// the checkout it needs no details and no stock, only the sitemap, so it can be big and wide: DISCOVER_PAGE_PRODUCTS slugs (5000;
// 0: only the products of readProducts) taken equally from up to PAGE_CHUNKS chunks chosen at random from all the chunks of the
// sitemap, not from the few of DISCOVER_CHUNKS. A small pool would be served from the caches (ISR, Varnish, Elasticsearch) after
// the first visits and make the results better than a visitor of a big catalog gets.
const PAGE_CHUNKS = 50;
const PAGE_PHRASES = 2000; // the phrases made of the slugs; every one is kept in every virtual user, so they are limited

function readPageSlugs() {
  const wanted = Math.max(0, Math.floor(number('DISCOVER_PAGE_PRODUCTS', 5000)));
  if (wanted === 0) {
    return [];
  }
  const keys = sample(sitemapChunkKeys(storeUrl, storeHost), PAGE_CHUNKS);
  const perChunk = Math.ceil(wanted / keys.length);
  const slugs = [];
  for (const key of keys) {
    slugs.push(...sample(sitemapChunkSlugs(storeUrl, storeHost, key), perChunk));
  }
  return slugs.slice(0, wanted);
}

// Phrases of the search from the slugs (words of 4 letters or more, without diacritics; the analysis of the index folds them).
function phrasesOfSlugs(slugs) {
  return sample(phrasesOf(slugs.map((slug) => slug.replace(/-/g, ' '))), PAGE_PHRASES);
}

// The products of the chunks: DISCOVER_PRODUCTS of them in all (the share of every chunk is equal), chosen at random from
// the slugs of the chunks, and for each its id, name and variants from the API (the sitemap gives only the slug).
function readProducts(keys) {
  const wanted = Math.max(1, number('DISCOVER_PRODUCTS', 60));
  const perChunk = Math.ceil(wanted / keys.length);
  const slugs = [];
  for (const key of keys) {
    let chunk;
    try {
      chunk = sitemapChunkSlugs(storeUrl, storeHost, key);
    } catch (error) {
      throw new Error(`setup: the chunk '${key}' cannot be read (${error.message}); is it a key of a chunk file /sitemaps/products/<key>.xml of the sitemap?`);
    }
    slugs.push(...sample(chunk, perChunk));
  }
  const products = [];
  for (const slug of slugs.slice(0, wanted)) {
    // A product that vanished since the sitemap was read is skipped.
    const details = apiGetOrNull(`/api/v1/products/${encodeURIComponent(slug)}`);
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

// The options and the price range of the listings of a few categories that have products: the facets of the filters of
// the search, without reading the listing of the whole catalog.
function readFacets(categories) {
  const options = new Set();
  let price = null;
  let found = 0;
  for (const category of sample(categories, FACET_ATTEMPTS)) {
    const listing = apiGet(`/api/v1/products?category=${category.id}&perPage=1`);
    if (listing.total === 0) {
      continue;
    }
    for (const axis of listing.facets.options || []) {
      for (const value of axis.values) {
        options.add(`${axis.axis}:${value.value}`);
      }
    }
    if (listing.facets.price) {
      price = price === null ? { ...listing.facets.price } : { min: Math.min(price.min, listing.facets.price.min), max: Math.max(price.max, listing.facets.price.max) };
    }
    found += 1;
    if (found >= FACET_CATEGORIES) {
      break;
    }
  }
  return { options: [...options], price };
}

// The input of a run, read from the public API: the paths of the categories, the slugs of the products, the phrases and
// the filters of the search and the variants that can be bought now. The products come from a few random chunks of the
// sitemap (the whole catalog is never listed), the phrases from their names, the filters from the facets of a few
// categories. The options of the run (the environment of k6): DISCOVER_CHUNKS (the keys of the chunks, separated with
// commas, instead of the random ones), DISCOVER_CHUNK_COUNT (3), DISCOVER_PRODUCTS (60), DISCOVER_PAGE_PRODUCTS (5000, the pool of the pages). Nothing is listed here by hand;
// an empty catalog stops the run.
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

  const facets = readFacets(nodes);

  const pageSlugs = readPageSlugs();
  const data = {
    categories,
    categoryLevels: categoryLevels(nodes),
    slugs: pageSlugs.length > 0 ? pageSlugs : products.map((product) => product.slug),
    phrases: [...new Set([...phrasesOf(products.map((product) => product.name)), ...phrasesOfSlugs(pageSlugs)])],
    options: facets.options,
    prices: priceWindows(facets.price),
    variants,
    providers,
    counts: { categories: categories.length, chunks: keys.length, products: products.length, pageProducts: pageSlugs.length, variants: variantCount, purchasable: variants.length },
  };
  console.log(`setup: ${data.counts.products} products from ${data.counts.chunks} chunks of the sitemap, ${data.slugs.length} slugs of the pages, ${data.phrases.length} search phrases, ${data.counts.purchasable} purchasable variants, ${data.options.length} options, ${data.prices.length} price windows`);
  for (const [what, list] of [['categories', data.categories], ['products', data.slugs], ['search phrases', data.phrases], ['purchasable variants', data.variants], ['payment providers', data.providers]]) {
    if (list.length === 0) {
      throw new Error(`setup: the API returned no ${what}; is the demo data loaded?`);
    }
  }
  return data;
}

export function pick(list) {
  return list[Math.floor(Math.random() * list.length)];
}

// One of the [name, weight] pairs, by weight.
export function pickWeighted(pairs) {
  const sum = pairs.reduce((total, pair) => total + pair[1], 0);
  let rest = Math.random() * sum;
  for (const [name, weight] of pairs) {
    rest -= weight;
    if (rest < 0) {
      return name;
    }
  }
  return pairs[pairs.length - 1][0];
}
