// PERF-4 (2026-11-30, RATE added for variant A): API directly, without Varnish. KIND: product | listing | cart_read | cart_write | order.
// Closed model (VUS for DUR). Every request has its own client address (CF-Connecting-IP, trusted by the API of the
// stack) so the per-address limits of the shop stay as in production and apply to each simulated client.
import http from 'k6/http';
import { check } from 'k6';
import exec from 'k6/execution';
import { Counter } from 'k6/metrics';
const BASE = __ENV.BASE;
const KIND = __ENV.KIND;
const SLUGS = open('/b/slugs.txt').trim().split(',');
const VARIANTS = open('/b/variants.txt').trim().split(',');
const CATEGORIES = open('/b/categories.txt').trim().split(',');
const VUS = parseInt(__ENV.VUS);
const placed = new Counter('orders_placed');
const replayed = new Counter('orders_replayed_same_id');
const dupBad = new Counter('orders_duplicate_mismatch');
// Response classes: s0 = no response (network error or timeout), s2/s4/s5 = 2xx/4xx/5xx (P10: 0 x 5xx after the return).
const cls = { 0: new Counter('s0'), 2: new Counter('s2'), 3: new Counter('s3'), 4: new Counter('s4'), 5: new Counter('s5') };
const rec = (r) => { cls[Math.floor(r.status / 100)].add(1); return r; };
export const options = {
  // RATE set: open model at RATE iterations per second (W14), otherwise the closed model with VUS.
  scenarios: { s: __ENV.RATE
    ? { executor: 'constant-arrival-rate', rate: parseInt(__ENV.RATE), timeUnit: '1s', duration: __ENV.DUR || '30s', preAllocatedVUs: VUS, maxVUs: VUS * 4 }
    : { executor: 'constant-vus', vus: VUS, duration: __ENV.DUR || '30s' } },
  summaryTrendStats: ['med', 'p(95)', 'p(99)', 'count'],
  setupTimeout: '300s',
  discardResponseBodies: false,
};
const rnd = (a) => a[Math.floor(Math.random() * a.length)];
const ip = () => `10.${1 + Math.floor(Math.random() * 250)}.${Math.floor(Math.random() * 256)}.${1 + Math.floor(Math.random() * 254)}`;
const H = (extra) => ({ timeout: __ENV.TIMEOUT || '60s', headers: Object.assign({ 'Content-Type': 'application/json', 'CF-Connecting-IP': ip() }, extra || {}) });
function newCart() {
  const r = http.post(`${BASE}/api/v1/guest-carts`, '{}', H());
  if (r.status !== 201) throw new Error(`cart not created: ${r.status} ${r.body}`);
  const id = r.json('id');
  const a = http.post(`${BASE}/api/v1/guest-carts/${id}/items`, JSON.stringify({ variantId: rnd(VARIANTS), quantity: 1 }), H());
  if (a.status < 200 || a.status > 299) throw new Error(`item not added: ${a.status} ${a.body}`);
  return { id, v: a.json('lines.0.variantId') || null };
}
export function setup() {
  const carts = [];
  if (KIND === 'cart_read' || KIND === 'cart_write') for (let i = 0; i < VUS; i++) carts.push(newCart());
  return { carts };
}
let n = 0;
export default function (data) {
  n++;
  let r;
  const c0 = data.carts.length ? data.carts[(exec.vu.idInTest - 1) % data.carts.length] : null;
  const cart = c0 ? c0.id : null;
  if (KIND === 'product') r = http.get(`${BASE}/api/v1/products/${rnd(SLUGS)}`, H());
  else if (KIND === 'listing') r = http.get(`${BASE}/api/v1/products?category=${rnd(CATEGORIES)}&page=${1 + (n % 3)}`, H());
  else if (KIND === 'cart_read') r = http.get(`${BASE}/api/v1/guest-carts/${cart}`, H());
  else if (KIND === 'cart_write') {
    r = http.put(`${BASE}/api/v1/guest-carts/${cart}/items/${c0.v}`, JSON.stringify({ quantity: 1 + (n % 2) }), H());
  } else if (KIND === 'order') {
    // One order per iteration, sent twice at once with the same Idempotency-Key: exactly one order may exist.
    const id = newCart().id;
    const c = http.get(`${BASE}/api/v1/guest-carts/${id}`, H());
    const opt = (c.json('delivery.options') || [])[0];
    const lines = (c.json('lines') || []).map((l) => ({ variantId: l.variantId, quantity: l.quantity }));
    const key = `perf4-${exec.vu.idInTest}-${n}-${Date.now()}`;
    const body = JSON.stringify({ cartId: id, email: `${key}@example.com`, fullName: 'Jan Kowalski', phone: '600100200', street: 'Długa 5/3',
      postalCode: '00-950', city: 'Warszawa', deliveryMethodId: opt.methodId, expectedLines: lines, expectedTotalGross: opt.totalGross });
    const h = H({ 'Idempotency-Key': key }).headers;
    const [a, b] = http.batch([
      ['POST', `${BASE}/api/v1/orders`, body, { headers: h, tags: { name: 'order' } }],
      ['POST', `${BASE}/api/v1/orders`, body, { headers: h, tags: { name: 'order' } }],
    ]);
    rec(a); rec(b);
    const ok = [a, b].filter((x) => x.status === 201 || x.status === 200);
    if (ok.length >= 1) placed.add(1);
    if (ok.length === 2) { if (a.json('id') === b.json('id')) replayed.add(1); else dupBad.add(1); }
    check(a, { ok: (x) => x.status === 201 || x.status === 200 || x.status === 409 });
    check(b, { ok: (x) => x.status === 201 || x.status === 200 || x.status === 409 });
    return;
  }
  rec(r);
  check(r, { ok: (x) => x.status === 200 });
}
