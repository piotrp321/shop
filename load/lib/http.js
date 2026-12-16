import crypto from 'k6/crypto';
import encoding from 'k6/encoding';
import http from 'k6/http';
import exec from 'k6/execution';
import { CHECKOUT_PATHS, apiHost, apiUrl, checkoutUrl, storeHost, storeOrigin, storeUrl } from './config.js';
import { record } from './metrics.js';
import { iterationRandom } from './random.js';

// The options every script shares. The url tag is left out of the system tags: /p<id>-<slug> has a value per product.
export const baseOptions = {
  systemTags: ['proto', 'status', 'method', 'name', 'group', 'check', 'error', 'error_code', 'scenario', 'expected_response'],
  summaryTrendStats: ['avg', 'min', 'med', 'p(90)', 'p(95)', 'p(99)', 'max', 'count'],
  noConnectionReuse: false,
  userAgent: 'shop-load-k6',
  // The setup of a run reads the products one by one, which on a big catalog takes longer than the default 60 s.
  setupTimeout: '5m',
};

// 409 and 429 are answers of the shop that the report counts apart: they are no failed requests. What stays failed
// (http_req_failed) is every other 4xx, 5xx and the network errors. Not for the smoke run: there any of them is a failure.
export function expectBusinessStatuses() {
  http.setResponseCallback(http.expectedStatuses({ min: 200, max: 399 }, 409, 429));
}

// A pool of test addresses (3fff::/20, the range of RFC 9637 for documentation): a new one for every iteration of a scenario,
// so that the limits count by client address as in production and the test does not hit the limit of one. The API and the store
// count an IPv6 address by its /56 prefix, so the addresses differ above it: the pool (18 for reads, 19 for the checkout) is the
// second hextet, the number of the iteration the third and the high byte of the fourth, and no address repeats within 16 million
// iterations of a scenario.
export function nextIp(pool) {
  const n = exec.scenario.iterationInTest;
  return `3fff:${pool.toString(16)}:${((n >> 8) & 65535).toString(16)}:${((n & 255) << 8).toString(16)}::1`;
}

// The state of one iteration: the address of the client, a cookie jar of its own (a new browser), the step of the ramp and the
// generator of its draws (lib/random.js).
export function newContext(pool, step) {
  return { ip: nextIp(pool), jar: new http.CookieJar(), step, random: iterationRandom() };
}

// The store behind a TLS-terminating ingress (its public address is https) that k6 calls over plain HTTP, as the cluster does
// (http://store:3000): the store sets its cookies with Secure, which k6 never sends back over HTTP, so the cart and the checkout would
// fail. The browser sends them back, since it talks to the public address.
const secureCookiesOverPlainHttp = storeUrl.startsWith('http:') && storeOrigin.startsWith('https:');

// Puts the cookies of an answer of the store into the jar of the iteration without Secure, so that the next request sends them back.
function keepSecureCookies(res, jar, base) {
  if (!secureCookiesOverPlainHttp) {
    return;
  }
  for (const cookies of Object.values(res.cookies)) {
    for (const cookie of cookies) {
      if (cookie.secure) {
        const options = { path: cookie.path, http_only: cookie.http_only, secure: false };
        if (cookie.max_age > 0) {
          options.max_age = cookie.max_age;
        }
        jar.set(base, cookie.name, cookie.value, options);
      }
    }
  }
}

function tagsOf(ctx, flow, kind) {
  const tags = { flow, kind };
  if (ctx.step !== undefined) {
    tags.step = String(ctx.step);
  }
  return tags;
}

const ACCEPT = 'text/html,application/xhtml+xml,application/json';

// The params of a request of the store (the client address, the Host header of the cluster, the tags of the flow and its name).
function paramsOf(ctx, flow, kind, extra) {
  const headers = { 'CF-Connecting-IP': ctx.ip, ...extra };
  if (storeHost !== '') {
    headers.Host = storeHost;
  }
  return { headers, jar: ctx.jar, tags: { ...tagsOf(ctx, flow, kind), name: `${flow}` }, timeout: '60s' };
}

function send(method, base, ctx, path, flow, kind, body, extra) {
  const tags = tagsOf(ctx, flow, kind);
  const params = paramsOf(ctx, flow, kind, extra);
  const res = method === 'GET' ? http.get(base + path, params) : http.post(base + path, body, params);
  record(res, tags);
  keepSecureCookies(res, ctx.jar, base);
  return res;
}

// The server of the store that answers a path: a prefix of CHECKOUT_PATHS (as a Prefix path of the ingress matches it: the
// path itself or the path followed by `/` or `?`) goes to CHECKOUT_URL.
export function storeBaseFor(path) {
  const checkout = CHECKOUT_PATHS.some((prefix) => path === prefix || path.startsWith(`${prefix}/`) || path.startsWith(`${prefix}?`));
  return checkout ? checkoutUrl : storeUrl;
}

// The RSC payload of a page, as the client router asks for it on a navigation: the RSC header, the router state of the root page
// and the `_rsc` parameter the client router computes from those headers (SHA-256 of `<prefetch>,<segment>,<tree>,<next-url>`,
// the first 12 bytes in base64url: next/dist/shared/lib/router/utils/cache-busting-search-param.js of Next.js 16.5). Next.js
// answers another value with a 307 to the right one. The tree has the shape the server validates
// (next/dist/server/app-render/types.js, flightRouterStateSchema: segment, children, url, refresh, a number of flags); another
// shape is a 500 of the store.
const RSC_TREE = encodeURIComponent(JSON.stringify(['', { children: ['__PAGE__', {}] }, null, null]));
const RSC_PARAM = encoding.b64encode(crypto.sha256(`0,0,${RSC_TREE},0`, 'binary').slice(0, 12), 'rawurl');

export function storeGetRsc(ctx, path, flow, kind) {
  const rscPath = `${path}${path.includes('?') ? '&' : '?'}_rsc=${RSC_PARAM}`;
  return send('GET', storeBaseFor(path), ctx, rscPath, flow, kind, null, { Accept: '*/*', RSC: '1', 'Next-Router-State-Tree': RSC_TREE });
}

// A page or an endpoint of the store, as the browser asks for it.
export function storeGet(ctx, path, flow, kind) {
  return send('GET', storeBaseFor(path), ctx, path, flow, kind, null, { Accept: ACCEPT });
}

// GET requests the browser sends at once (the [flow, path] pairs, all of the kind given), in one http.batch of k6, each with its own
// tags as storeGet has them. Returns the answers in the order of the pairs.
export function storeGetAll(ctx, requests, kind) {
  const calls = requests.map(([flow, path]) => {
    return ['GET', storeBaseFor(path) + path, null, paramsOf(ctx, flow, kind, { Accept: ACCEPT })];
  });
  const responses = http.batch(calls);
  responses.forEach((res, i) => {
    record(res, tagsOf(ctx, requests[i][0], kind));
    keepSecureCookies(res, ctx.jar, storeBaseFor(requests[i][1]));
  });
  return responses;
}

// A write of the BFF of the store: JSON with the Origin of the store (it refuses any other).
export function storePost(ctx, path, flow, kind, payload, extra) {
  const headers = { 'Content-Type': 'application/json', Origin: storeOrigin, ...extra };
  return send('POST', storeBaseFor(path), ctx, path, flow, kind, JSON.stringify(payload), headers);
}

const apiHeaders = () => (apiHost === '' ? {} : { Host: apiHost });

function apiRequest(path, extra = {}) {
  return http.get(apiUrl + path, { headers: apiHeaders(), tags: { name: 'setup' }, timeout: '60s', ...extra });
}

// The public API, for the data of the run (setup).
export function apiGet(path) {
  const res = apiRequest(path);
  if (res.status !== 200) {
    throw new Error(`setup: GET ${path} answered ${res.status}`);
  }
  return res.json();
}

// apiGet of several paths, `atOnce` of them in parallel (one http.batch each), the answers in the order of the paths.
export function apiGetAll(paths, atOnce = 8) {
  const headers = apiHeaders();
  const out = [];
  for (let from = 0; from < paths.length; from += atOnce) {
    const part = paths.slice(from, from + atOnce);
    http.batch(part.map((path) => ['GET', apiUrl + path, null, { headers, tags: { name: 'setup' }, timeout: '60s' }])).forEach((res, i) => {
      if (res.status !== 200) {
        throw new Error(`setup: GET ${part[i]} answered ${res.status}`);
      }
      out.push(res.json());
    });
  }
  return out;
}

// Like apiGet, but a missing resource (404) is null. The 404 is an expected answer of this request, so it does not count to
// http_req_failed (the threshold of the smoke run).
export function apiGetOrNull(path) {
  const res = apiRequest(path, { responseCallback: http.expectedStatuses(200, 404) });
  if (res.status === 404) {
    return null;
  }
  if (res.status !== 200) {
    throw new Error(`setup: GET ${path} answered ${res.status}`);
  }
  return res.json();
}
