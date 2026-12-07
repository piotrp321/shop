// replica-check.js (benchmark D/E, not part of load/ of the repository): the invalidation of the local caches of every replica.
// For each of CHECK_PRODUCTS products of SLUGS: its page is read twice from every replica (into the cache of each), the price of its
// first variant is changed by 1 grosz through the API of the panel, then the page of every replica (and of Varnish) is polled until
// it shows the new price. Prints per product and replica the seconds from the answer of the write to the new price, or "stale".
//   REPLICAS=http://store:3000,http://store-2:3000 VARNISH=http://varnish SLUGS=a,b,c API_URL=http://api KEYCLOAK_URL=http://keycloak:8080
import http from 'k6/http';
import { sleep } from 'k6';
import { PanelSession, apiParams, apiUrl, getJson } from './lib/admin.js';

export const options = { vus: 1, iterations: 1, thresholds: {} };
const replicas = __ENV.REPLICAS.split(',');
const targets = [...replicas, ...(__ENV.VARNISH ? [__ENV.VARNISH] : [])];
const slugs = __ENV.SLUGS.split(',');
const timeout = Number(__ENV.CHECK_TIMEOUT_SECONDS || 90);

// The price as the page shows it in its JSON-LD offer ("price":"123.45") or in text (123,45 with any thousands separator).
function shows(body, gross) {
  const zl = Math.floor(gross / 100), gr = String(gross % 100).padStart(2, '0');
  if (body.includes(`"price":"${zl}.${gr}"`) || body.includes(`"price":${zl}.${gr}`)) return true;
  const grouped = String(zl).replace(/\B(?=(\d{3})+(?!\d))/g, '(?:\\s|&nbsp;| | )?');
  return new RegExp(`${grouped},${gr}`).test(body);
}

export default function () {
  const session = new PanelSession();
  const rows = [];
  for (const slug of slugs) {
    const details = getJson(`/api/v1/products/${encodeURIComponent(slug)}`, null, true);
    if (details === null) { rows.push(`${slug} missing`); continue; }
    const variantId = details.variants[0].variantId;
    const prices = getJson(`/api/v1/admin/prices?productId=${details.id}`, session).items;
    const listed = prices[0].variants.find((v) => v.variantId === variantId);
    if (!listed || !listed.price) { rows.push(`${slug} no price`); continue; }
    const old = listed.price.gross;
    for (const t of targets) for (let i = 0; i < 2; i++) {
      const r = http.get(`${t}/p/${slug}`, { tags: { name: 'warm' } });
      if (i === 1 && !shows(r.body, old)) rows.push(`${slug} ${t} does not show the old price ${old} (status ${r.status}, x-nextjs-cache ${r.headers['X-Nextjs-Cache']})`);
    }
    const gross = old > 1 ? old - 1 : old + 1;
    const res = http.request('PUT', `${apiUrl}/api/v1/admin/variants/${variantId}/price`, JSON.stringify({ gross, version: listed.price.version }),
      apiParams('price', { Authorization: session.authorizationSync(), 'Content-Type': 'application/json' }));
    if (res.status >= 300) { rows.push(`${slug} write ${res.status} ${String(res.body).slice(0, 200)}`); continue; }
    const at = Date.now();
    const seen = {};
    while (Object.keys(seen).length < targets.length && Date.now() - at < timeout * 1000) {
      for (const t of targets) {
        if (seen[t] !== undefined) continue;
        const r = http.get(`${t}/p/${slug}`, { tags: { name: 'poll' } });
        if (r.status === 200 && shows(r.body, gross)) seen[t] = (Date.now() - at) / 1000;
      }
      sleep(0.25);
    }
    rows.push(`${slug} ${old}->${gross} ` + targets.map((t) => `${t.replace('http://', '')} ${seen[t] === undefined ? 'stale' : seen[t].toFixed(1) + 's'}`).join('  '));
  }
  console.log('\n' + rows.join('\n'));
}
