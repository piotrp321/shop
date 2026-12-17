import type { NextRequest } from "next/server";
import type { ApiClient } from "@/api/client";
import { isBuyerOf } from "@/auth/buyer";
import { readSignedValue, SESSION_COOKIE } from "@/auth/cookies";
import { clearSessionCookie, json, logFailure, noStore } from "@/auth/responses";
import { invalidBody, readJsonObject, refuseForeignWrite } from "@/cart/bff";
import { CART_COOKIE, clearCartCookie, readCartId } from "@/cart/cookies";
import type { CartDeps } from "@/cart/deps";
import { applyGuestCartMerge, type GuestCartMerge, mergeGuestCart } from "@/cart/merge";
import {
  CUSTOMER_ONLY_ORDER_FIELDS,
  CUSTOMER_ORDER_FIELDS,
  GUEST_ORDER_FIELDS,
  type OrderResult,
  type OrderView,
  pickFields,
  placeCustomerOrder,
  placeGuestOrder,
  rateLimited,
  withRetryAfter,
} from "./api";
import { GUEST_BUYER } from "./buyer";
import { forwardingClientIp } from "@/lib/client-ip";
import { setOrderConfirmation } from "./cookies";
import { listPaymentProviders, startCustomerPayment, startGuestPayment } from "./payment-api";
import { CART_EMPTY_TYPE, CHECKOUT_BUYER_CHANGED_TYPE, DISCOUNT_CODE_ATTEMPTS_TYPE } from "./problems";

const CART_EMPTY = "Koszyk jest pusty.";
const BUYER_CHANGED = "Od wczytania kasy zmienił się kupujący. Nie złożyliśmy zamówienia.";
const CHOOSE_PROVIDER = "Wybierz sposób płatności.";
const CHECKOUT_UPDATED = "Kasa została zaktualizowana. Odśwież stronę.";

type Outcome = { status: number; body: unknown; retryAfter?: string };
/** What the answer does to the browser's cookies, as in the cart BFF, plus the confirmation of a placed order. */
type Effects = { clearCart?: boolean; merge?: GuestCartMerge; endedSession?: boolean; order?: OrderView };

/** The browser's choice of the provider, checked against the list of the API before anything is placed. */
type Choice = { provider: string };

/** Who the order is placed for: the guest of `store_cart`, or the customer of the session with its fresh token. */
type Buyer = { kind: "guest" } | { kind: "customer"; sessionId: string; accessToken: string };

/**
 * `POST /api/checkout`: places the order of the whole cart and starts its payment at the provider the browser chose
 * (`provider` of the body, one of `GET /api/v1/payment-providers`; anything else is a 422 for that field, an
 * unreadable list a 503, both before anything is placed). The customer's cart with a session (after the merge of
 * `store_cart`, as before every cart operation), otherwise the guest cart of `store_cart`. The browser chooses the
 * `Idempotency-Key` and sends it again on a retry; the payment start carries the same key. Answers 201/200
 * `{ number, redirectUrl }` with the signed confirmation cookie (`redirectUrl` is null when the payment could not be
 * started: the order stands and the confirmation page offers the payment again), 404, 409 and 422 of the API with
 * their `detail` and `violations` (and the `type` of a 409, which names its cause), 429 of the rate limit of the API
 * with its `detail` and `Retry-After` (nothing is placed, so the browser retries with its key), 401 when the session
 * ended and 503 for the rest. Every call of the API carries the address of the client (`forwardingClientIp`). Nothing
 * here computes a price or a total: the API takes lines and prices from the cart and Pricing.
 *
 * Before anything else the BFF checks the buyer (`checkBuyer`): `buyer` of the body is the buyer the checkout showed,
 * and the order is placed only when it is the one of the session; the account of the order still comes from the
 * session alone, and `buyer` never reaches the API.
 */
export async function runCheckout(request: NextRequest, cartDeps: CartDeps): Promise<Response> {
  const deps: CartDeps = { ...cartDeps, api: (accessToken) => forwardingClientIp(cartDeps.api(accessToken), request) };
  const refused = refuseForeignWrite(request, deps.config.storeUrl, true);
  if (refused) {
    return refused;
  }
  const idempotencyKey = request.headers.get("idempotency-key");
  const body = await readJsonObject(request);
  if (body instanceof Response) {
    return body;
  }
  if (!idempotencyKey || !body) {
    return invalidBody();
  }
  if (!Object.hasOwn(body, "buyer")) {
    // A checkout page opened before the buyer check sends none; it shows the `detail` of a 422 without violations.
    return problem({ detail: CHECKOUT_UPDATED }, 422);
  }
  if (typeof body.buyer !== "string" || body.buyer === "") {
    return invalidBody();
  }

  const effects: Effects = {};
  const cartCookie = request.cookies.get(CART_COOKIE)?.value;
  let outcome: Outcome;
  try {
    const sessionId = readSignedValue(request.cookies.get(SESSION_COOKIE)?.value, deps.config.sessionSecret);
    const buyer = await checkBuyer(body.buyer, sessionId, deps, effects);
    if ("status" in buyer) {
      return finish(buyer, effects, deps);
    }
    const providers = await listPaymentProviders(deps.api());
    if (providers === null) {
      console.error("The list of payment providers is not available.");
      return finish({ status: 503, body: {} }, effects, deps);
    }
    if (typeof body.provider !== "string" || !providers.some(({ code }) => code === body.provider)) {
      return finish({ status: 422, body: { violations: [{ propertyPath: "provider", title: CHOOSE_PROVIDER }] } }, effects, deps);
    }
    const choice: Choice = { provider: body.provider };
    outcome =
      buyer.kind === "customer"
        ? await placeForCustomer(buyer, cartCookie, idempotencyKey, body, choice, deps, effects)
        : await placeForGuest(cartCookie, idempotencyKey, body, choice, deps, effects);
  } catch (error) {
    logFailure("Checkout request failed", error);
    outcome = { status: 503, body: {} };
  }
  return finish(outcome, effects, deps);
}

function finish({ status, body, retryAfter }: Outcome, effects: Effects, { config }: CartDeps): Response {
  const response = withRetryAfter(status >= 400 ? problem(body, status) : json(body, status), retryAfter);
  if (effects.clearCart) {
    clearCartCookie(response, config.storeUrl);
  }
  if (effects.merge) {
    applyGuestCartMerge(response, effects.merge, config);
  }
  if (effects.order) {
    const { orderId, number, email, totals, accessToken } = effects.order;
    setOrderConfirmation(response, { orderId, number, email, totalGross: totals.gross, currency: totals.currency, accessToken }, config);
  }
  return effects.endedSession ? clearSessionCookie(response, config.storeUrl) : noStore(response);
}

/** A refusal of the checkout as a problem (RFC 9457): the browser tells it by this media type from a page of a proxy (K14). */
function problem(body: unknown, status: number) {
  const response = json(body, status);
  response.headers.set("Content-Type", "application/problem+json");
  return response;
}

/**
 * The answer for the browser. Refusals the browser can act on keep their `detail` and `violations`, a 409 also its
 * `type` as the API sent it; the rest is a 503.
 */
async function toOutcome(result: OrderResult, effects: Effects, api: ApiClient, idempotencyKey: string, { provider }: Choice): Promise<Outcome> {
  if (result.ok) {
    effects.order = result.data;
    const redirectUrl = await startPayment(api, result.data, idempotencyKey, provider);
    return { status: result.status, body: { number: result.data.number, redirectUrl } };
  }
  if (result.status === 409) {
    return { status: 409, body: { type: result.type, detail: result.detail, violations: result.violations } };
  }
  if (result.status === 404 || result.status === 422) {
    return { status: result.status, body: { detail: result.detail, violations: result.violations } };
  }
  if (result.status === 429) {
    const limited = rateLimited(result);
    // The limit of the code attempts is told apart by its `type`: the page says the order passes without the code.
    return result.type === DISCOUNT_CODE_ATTEMPTS_TYPE ? { ...limited, body: { ...limited.body, type: result.type } } : limited;
  }
  // Includes a 400 or 415 of the API (a bug of this BFF, nothing the browser can fix) and a 401 of the guest endpoint.
  console.error(`The API answered ${result.status} to an order.`);
  return { status: 503, body: {} };
}

/**
 * Starts the payment of the order just placed (or placed by the same request before) with the key of the placement and
 * answers the address of the provider. Any failure leaves the order as it is and answers null: the customer pays from
 * the confirmation page, and this includes the 409 of the same key meeting another provider and the 429 of the rate
 * limit of the payment starts. The log names the status
 * only, never the access token.
 */
async function startPayment(api: ApiClient, order: OrderView, idempotencyKey: string, provider: string): Promise<string | null> {
  try {
    const result =
      order.accessToken === null
        ? await startCustomerPayment(api, order.orderId, idempotencyKey, provider)
        : await startGuestPayment(api, order.orderId, order.accessToken, idempotencyKey, provider);
    if (result.ok) {
      return result.data.redirectUrl;
    }
    console.error(`The API answered ${result.status} to the start of a payment.`);
  } catch (error) {
    logFailure("The start of a payment failed", error);
  }
  return null;
}

/** Deletes the session and answers 401: the browser drops its cookie and shows the expired session. */
async function endSession(sessionId: string, deps: CartDeps, effects: Effects): Promise<Outcome> {
  await deps.sessions.delete(sessionId);
  effects.endedSession = true;
  return { status: 401, body: {} };
}

/**
 * Compares `shown`, the buyer the checkout showed (`"guest"` or the tag of an account from `/auth/session`), with the
 * session of the request, before any call of the API (docs/features/cart-order-consistency/spec.md, Z4):
 *
 * - no session (no cookie, or one the store did not sign): the guest order for the guest; for an account a 401 that
 *   drops the cookie, never a guest order;
 * - a session: its token is refreshed as before every call of the API (`freshAccessToken`, which may read Redis on
 *   its own), then the sub is read from the same session and compared in constant time (`isBuyerOf`). The token and
 *   the sub are of one session id, and a refresh keeps the sub, so a refresh is never a change of the buyer. Another
 *   buyer (the guest, another account) is a 409 `checkout-buyer-changed` with nothing merged or sent; a session that
 *   is gone or cannot be refreshed a 401 that ends it; Redis or Keycloak down throws (503, the session stays).
 */
async function checkBuyer(shown: string, sessionId: string | null, deps: CartDeps, effects: Effects): Promise<Buyer | Outcome> {
  if (sessionId === null) {
    if (shown === GUEST_BUYER) {
      return { kind: "guest" };
    }
    effects.endedSession = true;
    return { status: 401, body: {} };
  }
  const accessToken = await deps.freshAccessToken(sessionId);
  if (!accessToken) {
    return endSession(sessionId, deps, effects);
  }
  const session = await deps.sessions.get(sessionId);
  if (!session) {
    return endSession(sessionId, deps, effects);
  }
  if (!isBuyerOf(shown, session.sub, deps.config.sessionSecret)) {
    return { status: 409, body: { type: CHECKOUT_BUYER_CHANGED_TYPE, detail: BUYER_CHANGED } };
  }
  return { kind: "customer", sessionId, accessToken };
}

async function placeForCustomer(
  { sessionId, accessToken }: Extract<Buyer, { kind: "customer" }>,
  cartCookie: string | undefined,
  idempotencyKey: string,
  body: Record<string, unknown>,
  choice: Choice,
  deps: CartDeps,
  effects: Effects,
): Promise<Outcome> {
  const api = deps.api(accessToken);
  // A failed merge keeps `store_cart` for the next request; the order is of the customer's cart as it is.
  effects.merge = await mergeGuestCart(cartCookie, deps.config.sessionSecret, api);
  if (effects.merge.kind === "rejected") {
    return endSession(sessionId, deps, effects);
  }
  const result = await placeCustomerOrder(api, idempotencyKey, pickFields(body, [...CUSTOMER_ORDER_FIELDS, ...CUSTOMER_ONLY_ORDER_FIELDS]));
  if (!result.ok && result.status === 401) {
    return endSession(sessionId, deps, effects);
  }
  return toOutcome(result, effects, api, idempotencyKey, choice);
}

async function placeForGuest(
  cartCookie: string | undefined,
  idempotencyKey: string,
  body: Record<string, unknown>,
  choice: Choice,
  deps: CartDeps,
  effects: Effects,
): Promise<Outcome> {
  const cartId = readCartId(cartCookie, deps.config.sessionSecret);
  if (cartId === null) {
    // No cart, or a cookie the store did not issue (cleared, as in the cart BFF): nothing to order.
    effects.clearCart = cartCookie !== undefined;
    return { status: 409, body: { type: CART_EMPTY_TYPE, detail: CART_EMPTY } };
  }
  const api = deps.api();
  const result = await placeGuestOrder(api, idempotencyKey, { cartId, ...pickFields(body, GUEST_ORDER_FIELDS) });
  if (!result.ok && result.status === 404) {
    // The only 404 of this endpoint: the cart is gone (unknown, expired or merged).
    effects.clearCart = true;
  }
  return toOutcome(result, effects, api, idempotencyKey, choice);
}
