import http from 'k6/http';

// The sitemap of the store as the crawler reads it: the index /sitemap.xml lists the chunk files /sitemaps/products/<key>.xml, and a
// chunk file lists the addresses /p<id>-<slug> of the published products of a range of the keys. The files are gzip XML (k6 unpacks them
// by itself). The key of a chunk is base64url text (the same as before the sitemap was written to files), so it goes to DISCOVER_CHUNKS
// and into the SQL of the stocks as it is.

const CHUNK_KEY = /\/sitemaps\/products\/([A-Za-z0-9_-]+)\.xml/;
const PRODUCT_PATH = /<loc>(?:https?:\/\/[^/<]+)?(\/p\d+-[^<]+)<\/loc>/;

function get(base, host, path) {
  const headers = host === '' ? {} : { Host: host };
  const res = http.get(base + path, { headers, tags: { name: 'setup' }, timeout: '60s' });
  if (res.status !== 200) {
    const error = new Error(`setup: GET ${path} of the sitemap answered ${res.status}`);
    error.status = res.status;
    throw error;
  }
  return res.body;
}

function matches(pattern, text) {
  const found = [];
  const each = new RegExp(pattern.source, 'g');
  let match = each.exec(text);
  while (match !== null) {
    found.push(match[1]);
    match = each.exec(text);
  }
  return found;
}

// The keys of all the chunks of the products, from the index of the sitemap at `base` (with the Host header `host` when it is not empty).
export function sitemapChunkKeys(base, host) {
  const keys = matches(CHUNK_KEY, get(base, host, '/sitemap.xml'));
  if (keys.length === 0) {
    throw new Error('setup: the index of the sitemap (/sitemap.xml) names no chunks of the products; is the catalog empty or the sitemap not generated?');
  }
  return keys;
}

// The paths /p<id>-<slug> of the published products of the chunk with this key.
export function sitemapChunkProducts(base, host, key) {
  return matches(PRODUCT_PATH, get(base, host, `/sitemaps/products/${encodeURIComponent(key)}.xml`)).map((path) => decodeURIComponent(path));
}

// The public id of a product path /p<id>-<slug>: what GET /api/v1/products/<id> takes.
export function productIdOf(path) {
  return Number(/^\/p(\d+)-/.exec(path)[1]);
}

// The slug of a product path /p<id>-<slug>.
export function productSlugOf(path) {
  return path.replace(/^\/p\d+-/, '');
}
