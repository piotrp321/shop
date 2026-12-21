import { check } from 'k6';
import exec from 'k6/execution';
import { MIX, RSC_NAVIGATION_SHARE } from './config.js';
import { pick, pickWeighted } from './data.js';
import { categoryVisit, productPath, searchVisit } from './mix.js';
import { storeBaseFor, storeGet, storeGetRsc, storePost } from './http.js';
import { iterationSeeded } from './random.js';
import { iterationsDone, ordersPlaced, paymentsStarted } from './metrics.js';

// A flow is what one visitor does: one page, or the steps of a cart. Every request carries the tags flow (what it is)
// and kind (read: the pages of the catalog, cart, checkout), which the summaries group by.

function ok(res, flow, kind, expected) {
  const statuses = expected || [200];
  return check(res, { [`${flow} answers ${statuses.join(' or ')}`]: (r) => statuses.includes(r.status) }, { flow, kind });
}

// What the browser asks for on its own after the HTML of any page of the store, without a click (the layout of apps/store:
// app/layout.tsx): the counter of the cart with the session of the account (HeaderSession, src/cart/HeaderSession.tsx), and
// only when the browser holds the presence marker the BFF sets together with a cart or a session (src/auth/presence.ts). A
// browser without it (a guest who has not added anything) asks for nothing: the switches of the deployment are in the HTML.
// So a view of an iteration, which is a new browser with an empty jar, makes this request only after a cart of its own has
// been made (the flow `cart`). It is a route of the store, not of the API, and it bypasses the caches of the pages. Tagged
// kind `page` and the flow `page_cart_summary`, so the numbers of the pages (kind `read`) stay what they were and it can be
// told apart. The menu (/api/menu) is read only when a menu is opened (DepartmentsMenu, MobileMenu), the static files and the
// images belong to other layers of cache: none of them is asked for.
const PAGE_LOAD = [['page_cart_summary', '/api/cart/summary']];
const PRESENCE_COOKIES = ['store_present', '__Host-store_present'];

export const PAGE_FLOWS = PAGE_LOAD.map(([flow]) => flow);

// Whether the browser of this iteration holds the presence marker (the jar of the iteration is its cookie store).
function hasPresenceMarker(ctx) {
  const cookies = ctx.jar.cookiesForURL(storeBaseFor('/api/cart/summary') + '/');
  return PRESENCE_COOKIES.some((name) => cookies[name] !== undefined && cookies[name].length > 0);
}

export function pageLoad(ctx) {
  if (!hasPresenceMarker(ctx)) {
    return;
  }
  // The answer is checked under its own flow.
  PAGE_LOAD.forEach(([flow, path]) => ok(storeGet(ctx, path, flow, 'page'), flow, 'page'));
}

// A page of the catalog and what the browser asks for after it, or, for RSC_NAVIGATION_SHARE of the views, a navigation of the
// client router to it (kind `rsc`: one request, the header and the switches stay from the page before).
function visit(ctx, path, flow) {
  if (RSC_NAVIGATION_SHARE > 0 && iterationSeeded('rsc', exec.scenario.name, exec.scenario.iterationInTest)() < RSC_NAVIGATION_SHARE) {
    ok(storeGetRsc(ctx, path, flow, 'rsc'), flow, 'rsc');
    return;
  }
  ok(storeGet(ctx, path, flow, 'read'), flow, 'read');
  pageLoad(ctx);
}

export function home(ctx) {
  visit(ctx, '/', 'home');
}

// A category of the tree and a page of its listing, filtered or sorted now and then, from the model of the traffic (lib/mix.js);
// `filter` true or false decides that instead of the model.
export function category(ctx, data, filter = undefined) {
  const { path, query, filtered } = categoryVisit(data, ctx.random, filter);
  visit(ctx, `${path}${query}`, filtered ? 'category_filtered' : 'category');
}

export function product(ctx, data) {
  visit(ctx, productPath(data, ctx.random), 'product');
}

// The search with a phrase, filtered or sorted now and then, from the model of the traffic (lib/mix.js); `filter` as in category.
export function search(ctx, data, filter = undefined) {
  const { path, query, filtered } = searchVisit(data, ctx.random, filter);
  visit(ctx, `${path}${query}`, filtered ? 'search_filtered' : 'search');
}

function addToCart(ctx, data, flow, kind) {
  const res = storePost(ctx, '/api/cart/items', flow, kind, { variantId: pick(data.variants, ctx.random).variantId, quantity: 1 });
  return ok(res, flow, kind, [200, 201]);
}

// The cart: an addition through the BFF (the first one makes the guest cart), the cart as the page asks for it, and the page.
export function cart(ctx, data) {
  addToCart(ctx, data, 'cart_add', 'cart');
  ok(storeGet(ctx, '/api/cart', 'cart_read', 'cart'), 'cart_read', 'cart');
  ok(storeGet(ctx, '/cart', 'cart_page', 'cart'), 'cart_page', 'cart');
  // The page of the cart is a page of the store with the header: this browser holds a cart now, so the header asks for its counter.
  pageLoad(ctx);
}

let counter = 0;

const CART_CHANGED = 'problems/cart-changed';

// A refusal that no load changes: the API took the list of the order for invalid (422) or for another cart than the one
// read just before (409 cart-changed). Either is a bug of this script, so it ends the run and says what the shop answered
// (status, type, detail and the fields of the violations) instead of hiding in a counter of 4xx or 409.
function abortOnRefusedOrder(res) {
  let body = {};
  try {
    body = res.json() || {};
  } catch (e) {
    body = {};
  }
  const type = typeof body.type === 'string' ? body.type : '';
  if (res.status !== 422 && !(res.status === 409 && type.includes(CART_CHANGED))) {
    return;
  }
  const fields = (Array.isArray(body.violations) ? body.violations : []).map((violation) => violation.propertyPath).join(', ');
  exec.test.abort(
    `the checkout order was refused: status ${res.status}, type ${type || '(none)'}, detail ${body.detail || '(none)'}, violations ${fields || '(none)'}`,
  );
}

// The guest checkout through POST /api/checkout of the store: one unit of a purchasable variant, then the order with the
// first delivery method of the cart and the start of its payment at a provider. The cart steps carry the kind checkout too, so the checkout scenario is one set of
// numbers. Returns true when the order was placed.
export function checkout(ctx, data) {
  const added = addToCart(ctx, data, 'checkout_cart', 'checkout');
  const cart = storeGet(ctx, '/api/cart', 'checkout_cart', 'checkout');
  ok(cart, 'checkout_cart', 'checkout');
  if (!added || cart.status !== 200) {
    return false;
  }
  // The lines the order must be placed for: the ones of the cart just read (variant and quantity), as the checkout of the
  // store sends the lines it shows.
  const lines = (cart.json('lines') || []).map((line) => ({ variantId: line.variantId, quantity: line.quantity }));
  const read = check(lines, { 'checkout_cart has lines': (l) => l.length > 0 }, { flow: 'checkout_cart', kind: 'checkout' });
  if (!read) {
    return false;
  }
  // The first delivery method the cart offers (the seed has several active ones); its total with the delivery is the expected total.
  const option = (cart.json('delivery.options') || [])[0];
  const offered = check(option, { 'checkout_cart offers a delivery method': (o) => o !== undefined }, { flow: 'checkout_cart', kind: 'checkout' });
  if (!offered) {
    return false;
  }
  counter += 1;
  const key = `load-${exec.vu.idInTest}-${exec.vu.iterationInInstance}-${counter}-${Date.now()}`;
  const res = storePost(
    ctx,
    '/api/checkout',
    'checkout',
    'checkout',
    {
      // Unique in every checkout: the API allows 3 unpaid orders per email (ABUSE-LIMITS, L6).
      email: `${key}@example.com`,
      fullName: 'Jan Kowalski',
      phone: '600100200',
      street: 'Długa 5/3',
      postalCode: '00-950',
      city: 'Warszawa',
      deliveryMethodId: option.methodId,
      expectedLines: lines,
      expectedTotalGross: option.totalGross,
      provider: pick(data.providers, ctx.random),
      // The buyer the checkout of the store shows a guest: without a session the store places only a guest order for it.
      buyer: 'guest',
    },
    { 'Idempotency-Key': key },
  );
  abortOnRefusedOrder(res);
  const placed = ok(res, 'checkout', 'checkout', [200, 201]);
  if (placed) {
    const body = res.json();
    ordersPlaced.add(1, { flow: 'checkout', kind: 'checkout' });
    if (typeof body.redirectUrl === 'string') {
      paymentsStarted.add(1, { flow: 'checkout', kind: 'checkout' });
    }
  }
  return placed;
}

// One iteration of the read and cart scenarios: one kind of the MIX by its weight.
export function browse(ctx, data) {
  switch (pickWeighted(MIX, ctx.random)) {
    case 'home':
      home(ctx);
      break;
    case 'category':
      category(ctx, data);
      break;
    case 'product':
      product(ctx, data);
      break;
    case 'search':
      search(ctx, data);
      break;
    default:
      cart(ctx, data);
  }
  iterationsDone.add(1, ctx.step === undefined ? {} : { step: String(ctx.step) });
}
