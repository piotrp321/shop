import createClient, { type Client, type ClientOptions } from "openapi-fetch";
import { isSearchSuggestions } from "@/catalog/listing-contract";
import { isMenuTree, type MenuCategory } from "@/catalog/menu";
import { conflictReason, DISCOUNT_CODE_ATTEMPTS_TYPE, type OrderConflictReason, type PaymentConflictReason, paymentConflictReason } from "@/checkout/problems";
import type { components, paths } from "./schema";

export type ApiClient = Client<paths>;

/**
 * The only place that talks to the API. Use it from the server only: `baseUrl` is the internal address.
 * `accessToken` adds a bearer header for endpoints that need a signed-in user.
 * `timeoutMs` aborts a request (and the reading of its body) that takes longer: the call then throws a `TimeoutError`.
 */
export function createApiClient(options: {
  baseUrl: string;
  accessToken?: string;
  headers?: Record<string, string>;
  fetch?: ClientOptions["fetch"];
  timeoutMs?: number;
}): ApiClient {
  const headers: Record<string, string> = { ...options.headers };
  if (options.accessToken) {
    headers.Authorization = `Bearer ${options.accessToken}`;
  }
  const client = createClient<paths>({
    baseUrl: options.baseUrl,
    fetch: options.fetch,
    headers: Object.keys(headers).length > 0 ? headers : undefined,
  });
  const timeoutMs = options.timeoutMs;
  if (timeoutMs !== undefined) {
    // Every request of the client gets its own limit, counted from its start; it bounds the answer and reading its body.
    client.use({ onRequest: ({ request }) => new Request(request, { signal: AbortSignal.any([request.signal, AbortSignal.timeout(timeoutMs)]) }) });
  }
  return client;
}

/**
 * Ends every request of `client` when `deadline` aborts, and lets none start after it: the deadline of one request of
 * the BFF (`withCartDeps`, `withAuthDeps`), whatever number of API calls it makes.
 */
export function abortWith(client: ApiClient, deadline: AbortSignal): ApiClient {
  client.use({
    onRequest: ({ request }) => {
      // Past the deadline the request is not sent at all.
      deadline.throwIfAborted();
      return new Request(request, { signal: AbortSignal.any([request.signal, deadline]) });
    },
  });
  return client;
}

/**
 * The limit of every catalog read of a page through `API_CATALOG_URL` (list, offers, tree, category redirect, product),
 * without retries (docs/features/overload-protection/spec.md, R3, D7): a search that hangs does not hold the render of
 * the store.
 */
export const CATALOG_READ_TIMEOUT_MS = 5000;

/**
 * The client of every read through Varnish (`API_CATALOG_URL`): the limit of `CATALOG_READ_TIMEOUT_MS` and no compression
 * of the answer. The API compresses its JSON for any client that accepts it, and the store would only decompress it again
 * on its way from Varnish inside the cluster; with `identity` Varnish keeps its single gzipped copy of the object and
 * unpacks it for this client on delivery.
 */
export function createCatalogClient(baseUrl: string): ApiClient {
  return createApiClient({ baseUrl, timeoutMs: CATALOG_READ_TIMEOUT_MS, headers: { "Accept-Encoding": "identity" } });
}

/**
 * The limit of every call of the BFF and the login through `API_INTERNAL_URL` (cart, checkout, payment, account,
 * docs/features/ops-guards/spec.md, D9), without retries: an API that hangs gives the browser a 503 (the BFF turns
 * the `TimeoutError` into it like any other failure) instead of holding the request of the store. A write that timed
 * out may still have been done: the checkout repeats an uncertain order with the same `Idempotency-Key`. It is also the
 * deadline of one request of the BFF (`abortWith`): all its API calls together, so that none of them is still running,
 * or starts, when the browser gives the request up after `BROWSER_TIMEOUT_MS` (docs/features/kasa-fixes/spec.md, K1).
 */
export const BFF_TIMEOUT_MS = 15_000;

/**
 * The limit of every call of the browser to the store's own endpoints (`/api/*`, `/auth/session`), longer than the limit
 * of the BFF on its calls of the API (`BFF_TIMEOUT_MS` of docs/features/ops-guards/spec.md): a connection that hangs
 * between the browser and the store (the network, the ingress) ends as a failure instead of leaving the page locked
 * (docs/features/kasa-fixes/spec.md, K1). A write that timed out may still have been done: the callers treat it as an
 * uncertain result (the cart reads itself again, the checkout repeats the order with the same `Idempotency-Key`).
 */
export const BROWSER_TIMEOUT_MS = 20_000;

/** `fetch` of the browser with `BROWSER_TIMEOUT_MS`; a call over the limit rejects with a `TimeoutError`, as a lost connection does. */
function fetchBff(input: string, init: RequestInit = {}): Promise<Response> {
  return fetch(input, { ...init, signal: AbortSignal.timeout(BROWSER_TIMEOUT_MS) });
}

/**
 * A sitemap file from Varnish (`API_CATALOG_URL`), which serves the bucket of the generated sitemap under the public
 * paths (`/sitemap.xml`, `/sitemaps/...`). Not an API endpoint, so it is a plain read, outside the Next.js data cache.
 */
export async function fetchSitemapFile(path: `/sitemap.xml` | `/sitemaps/${string}`): Promise<Response> {
  const baseUrl = process.env.API_CATALOG_URL;
  if (!baseUrl) {
    throw new Error("API_CATALOG_URL is not set.");
  }
  return fetch(`${baseUrl.replace(/\/+$/, "")}${path}`, { cache: "no-store" });
}

/**
 * Body of the store's own `GET /auth/session` (route handler in app/auth/session): never tokens, the sub or the session
 * id. `name` falls back to the e-mail when the account has no name; `email` is the address of the account (the checkout
 * confirms orders to it); `buyer` is the tag of the account the checkout sends back with the order (`PlaceOrderInput`).
 */
export type AccountSession = { name: string; email: string; buyer: string } | null;

export type AccountSessionResult = { status: "ok"; session: AccountSession } | { status: "unavailable" };

/**
 * For the browser: asks the store's `/auth/session` (same origin, so the session cookie goes along) who is signed
 * in. It does not talk to the API; the store's server does that with the token from the session.
 */
export async function loadAccountSession(): Promise<AccountSessionResult> {
  try {
    const response = await fetchBff("/auth/session", { credentials: "same-origin", cache: "no-store" });
    if (!response.ok) {
      return { status: "unavailable" };
    }
    return { status: "ok", session: (await response.json()) as AccountSession };
  } catch {
    return { status: "unavailable" };
  }
}

/** Sentry of the browser in `/api/site`: `null` without a DSN on the server. */
export type SiteSentry = { dsn: string; environment: string | null; release: string | null };

/**
 * Body of the store's own `GET /api/site` (route handler in app/api/site): the switches of this deployment and the
 * configuration of Sentry for the browser (a missing `sentry` is `null`).
 */
export type SiteSwitches = { demoNotice: boolean; customerAccounts: boolean; sentry?: SiteSentry | null };

/** The state of a store without the variables, and of a failed read. */
export const DEFAULT_SITE_SWITCHES = { demoNotice: false, customerAccounts: true, sentry: null } satisfies SiteSwitches;

const nullableText = (value: unknown) => value === null || typeof value === "string";

function siteSentry(value: unknown): SiteSentry | null {
  if (typeof value !== "object" || value === null) {
    return null;
  }
  const { dsn, environment, release } = value as Record<string, unknown>;
  if (typeof dsn !== "string" || dsn === "" || !nullableText(environment) || !nullableText(release)) {
    return null;
  }
  return { dsn, environment: environment as string | null, release: release as string | null };
}

/**
 * For the browser: asks the store's `/api/site` (same origin) for the switches of this deployment; the browser keeps
 * the answer for the time the route allows (five minutes), so the pages of a visit share one read. A failed read, an
 * error status or a body that is not JSON gives the defaults, and so does every switch that is not a boolean and a
 * configuration of Sentry that is not one (no Sentry). Never rejects.
 */
export async function loadSiteSwitches(): Promise<SiteSwitches> {
  try {
    const response = await fetchBff("/api/site", { credentials: "same-origin" });
    if (!response.ok) {
      return DEFAULT_SITE_SWITCHES;
    }
    const body = (await response.json()) as Partial<Record<keyof SiteSwitches, unknown>> | null;
    return {
      demoNotice: typeof body?.demoNotice === "boolean" ? body.demoNotice : DEFAULT_SITE_SWITCHES.demoNotice,
      customerAccounts:
        typeof body?.customerAccounts === "boolean" ? body.customerAccounts : DEFAULT_SITE_SWITCHES.customerAccounts,
      sentry: siteSentry(body?.sentry),
    };
  } catch {
    return DEFAULT_SITE_SWITCHES;
  }
}

/**
 * Reads and drops the body of an answer the caller does not use: a body left unread keeps the request open in the
 * browser (the page never goes network idle).
 */
async function discardBody(response: Response): Promise<void> {
  await response.arrayBuffer().catch(() => undefined);
}

/**
 * The panels of the department menu from the store's own `GET /api/menu` (route handler in app/api/menu), or `null`
 * on any failure (status, network, a body that is not a menu tree); the menu then shows an error with a retry. Never
 * rejects. The browser may keep the answer for the minute the route allows.
 */
export async function loadMenu(): Promise<MenuCategory[] | null> {
  try {
    const response = await fetchBff("/api/menu", { credentials: "same-origin" });
    if (!response.ok) {
      await discardBody(response);
      return null;
    }
    const body: unknown = await response.json();
    return isMenuTree(body) ? body : null;
  } catch {
    return null;
  }
}

/** The suggestions of the search box (`components["schemas"]["SearchSuggestions"]`), as the store's route passes them on. */
export type SearchSuggestionsAnswer = components["schemas"]["SearchSuggestions"];

/**
 * The suggestions for `phrase` from the store's own `GET /api/search-suggestions` (route handler in
 * app/api/search-suggestions), or `null` on any failure (status, network, an answer that is not the suggestions, the
 * request cancelled through `signal`). Never rejects; the box tells an error from a cancelled request by its own state.
 */
export async function loadSearchSuggestions(phrase: string, signal?: AbortSignal): Promise<SearchSuggestionsAnswer | null> {
  try {
    const response = await fetch(`/api/search-suggestions?q=${encodeURIComponent(phrase)}`, { credentials: "same-origin", signal });
    if (!response.ok) {
      await discardBody(response);
      return null;
    }
    const body: unknown = await response.json();
    return isSearchSuggestions(body) ? body : null;
  } catch {
    return null;
  }
}

/**
 * Body of the store's own `GET /api/cart/summary` (route handler in app/api/cart/summary): the counter of the header and
 * the account of the session (as `/auth/session` gives it), so that the header asks one route per page. Without
 * `session` when the account could not be read (or a replica of an older build answered): the header reads it from
 * `/auth/session`.
 */
export type CartSummaryBody = { itemCount: number; notice: "merge_truncated" | null; session?: AccountSession };

export type CartView = components["schemas"]["CartView"];

/**
 * Why a call to the store's cart endpoints did not give data. `detail` is the Polish text of the API, when there is
 * one. `invalid` is the discount code of a read that the API refuses outright (too long): `detail` is for its field.
 * `rate_limited` is a 429 of the rate limit of the API; the pages show their own text for their place (no `detail`).
 */
export type CartFailure = { status: "conflict" | "not_found" | "unauthorized" | "invalid" | "rate_limited" | "failed"; detail?: string };

export type CartResult<T> = { status: "ok"; data: T } | CartFailure;

async function callCart<T>(path: string, init: { method: string; body?: unknown } = { method: "GET" }): Promise<CartResult<T>> {
  try {
    const response = await fetchBff(path, {
      method: init.method,
      credentials: "same-origin",
      cache: "no-store",
      ...(init.body === undefined
        ? {}
        : { headers: { "Content-Type": "application/json" }, body: JSON.stringify(init.body) }),
    });
    if (response.ok) {
      return { status: "ok", data: (await response.json()) as T };
    }
    switch (response.status) {
      case 401:
        return { status: "unauthorized" };
      case 429:
        return { status: "rate_limited" };
      case 400:
      case 404:
      case 409: {
        const body = (await response.json().catch(() => null)) as { detail?: unknown } | null;
        const detail = typeof body?.detail === "string" ? body.detail : undefined;
        return { status: response.status === 400 ? "invalid" : response.status === 404 ? "not_found" : "conflict", detail };
      }
      default:
        return { status: "failed" };
    }
  } catch {
    return { status: "failed" };
  }
}

/** For the browser: the cart pages and buttons talk to the store's `/api/cart/*`, never to the API. */
export const loadCart = (discountCode?: string) =>
  callCart<CartView>(discountCode === undefined ? "/api/cart" : `/api/cart?${discountCodeQuery(discountCode)}`);

/** `encodeURIComponent` throws on a lone surrogate; `URLSearchParams` turns it into U+FFFD. A space stays `%20`. */
const discountCodeQuery = (discountCode: string) => new URLSearchParams({ discountCode }).toString().replace(/\+/g, "%20");

export const loadCartSummary = () => callCart<CartSummaryBody>("/api/cart/summary");

/** The one Web Locks API lock that the cart writes of all tabs of the store in this browser take in turn. */
const CART_WRITE_LOCK = "store-cart-write";

let lastWrite: Promise<unknown> = Promise.resolve();

/**
 * Runs the writes to the cart one after another. Two first additions of a guest started together would each create
 * a guest cart, and the last cookie would win; started one after another, the second finds the cart of the first.
 * The queue orders the writes of this tab; each write also holds the cart lock of Web Locks API, when the browser has
 * it (a secure context), so the writes of other tabs wait too. A failed write does not hold back the next one.
 */
function queueWrite<T>(write: () => Promise<CartResult<T>>): Promise<CartResult<T>> {
  const locked = () => underCartLock(write);
  const result = lastWrite.then(locked, locked);
  lastWrite = result.catch(() => undefined);
  return result;
}

/** A lock request the browser refuses (e.g. a `SecurityError`) gives `failed` without sending the write. */
async function underCartLock<T>(write: () => Promise<CartResult<T>>): Promise<CartResult<T>> {
  const locks = globalThis.navigator?.locks as LockManager | undefined;
  if (locks === undefined) {
    return write();
  }
  try {
    return await locks.request(CART_WRITE_LOCK, { mode: "exclusive" }, write);
  } catch {
    return { status: "failed" };
  }
}

export const addCartItem = (variantId: string, quantity: number) =>
  queueWrite(() => callCart<CartView>("/api/cart/items", { method: "POST", body: { variantId, quantity } }));

export const changeCartItemQuantity = (variantId: string, quantity: number) =>
  queueWrite(() =>
    callCart<CartView>(`/api/cart/items/${encodeURIComponent(variantId)}`, { method: "PATCH", body: { quantity } }),
  );

export const removeCartItem = (variantId: string) =>
  queueWrite(() => callCart<CartView>(`/api/cart/items/${encodeURIComponent(variantId)}`, { method: "DELETE" }));

export type CustomerOrderList = components["schemas"]["CustomerOrderList"];
export type CustomerOrderListItem = components["schemas"]["CustomerOrderListItem"];
export type CustomerOrder = components["schemas"]["CustomerOrder"];
export type CustomerOrderStatus = components["schemas"]["CustomerOrderStatus"];
export type CustomerInvoice = components["schemas"]["CustomerInvoice"];

/** Why a call to the store's order history endpoints did not give data: `unauthorized` is a session that is over. */
export type AccountResult<T> = { status: "ok"; data: T } | { status: "unauthorized" | "not_found" | "failed" };

async function callAccount<T>(path: string, headers?: Record<string, string>): Promise<AccountResult<T>> {
  try {
    const response = await fetchBff(path, { method: "GET", credentials: "same-origin", cache: "no-store", ...(headers ? { headers } : {}) });
    if (response.status !== 200) await discardBody(response);
    switch (response.status) {
      case 200:
        return { status: "ok", data: (await response.json()) as T };
      case 401:
        return { status: "unauthorized" };
      case 404:
        return { status: "not_found" };
      default:
        return { status: "failed" };
    }
  } catch {
    // A network error and a body that is no JSON.
    return { status: "failed" };
  }
}

/**
 * For the browser: a page of the order history from the store's `/api/account/orders`; `after` is the `nextCursor` of
 * the previous page. Never rejects.
 */
export const loadCustomerOrders = (after?: string) =>
  callAccount<CustomerOrderList>(after === undefined ? "/api/account/orders" : `/api/account/orders?after=${encodeURIComponent(after)}`);

/** For the browser: one order of the customer from the store's `/api/account/orders/<id>`. Never rejects. */
export const loadCustomerOrder = (orderId: string) => callAccount<CustomerOrder>(`/api/account/orders/${encodeURIComponent(orderId)}`);

/** For the browser: the invoices and corrections of an order of the customer from the store's BFF. Never rejects. */
export const loadOrderInvoices = (orderId: string) =>
  callAccount<CustomerInvoice[]>(`/api/account/orders/${encodeURIComponent(orderId)}/invoices`);

/** Why a PDF of a document was not given: `rate_limited` is the download limit of the account. */
export type InvoicePdfResult = { status: "ok"; file: Blob; fileName: string } | { status: "unauthorized" | "not_found" | "rate_limited" | "failed" };

/** For the browser: the PDF of a document of the customer from the store's BFF, with its file name. Never rejects. */
export async function downloadInvoicePdf(invoiceId: string): Promise<InvoicePdfResult> {
  try {
    // Without `BROWSER_TIMEOUT_MS`: the limit would also cut the reading of a large file that is still coming. A read
    // locks nothing on the page.
    const response = await fetch(`/api/account/invoices/${encodeURIComponent(invoiceId)}/pdf`, {
      method: "GET",
      credentials: "same-origin",
      cache: "no-store",
    });
    switch (response.status) {
      case 200: {
        const fileName = /filename="([^"]+)"/.exec(response.headers.get("content-disposition") ?? "")?.[1] ?? "dokument.pdf";
        return { status: "ok", file: await response.blob(), fileName };
      }
      case 401:
        return { status: "unauthorized" };
      case 404:
        return { status: "not_found" };
      case 429:
        return { status: "rate_limited" };
      default:
        return { status: "failed" };
    }
  } catch {
    return { status: "failed" };
  }
}

/**
 * For the browser: an order of a guest from the store's `/api/orders/<id>`, by the access token of the link of its
 * status page (sent in a header, never in the address). The BFF never answers 401. Never rejects.
 */
export const loadGuestOrder = (orderId: string, accessToken: string) =>
  callAccount<CustomerOrder>(`/api/orders/${encodeURIComponent(orderId)}`, { "Order-Access-Token": accessToken });

export type ReturnRequest = components["schemas"]["ReturnRequest"];
export type ReturnRequestKind = ReturnRequest["kind"];
export type ReturnRequestInput = components["schemas"]["SubmitReturnRequestRequest"];

/** Who submits a return request: the signed-in customer, or a guest by the access token of the link of the order. */
export type ReturnRequestSubmitter = { orderId: string; accessToken?: string };

/**
 * How a submission of a return request ended. `detail` and `violations` are the Polish texts of the API; `windowClosed`
 * is the `type` of a 409 that tells the time of the kind is over (or the order is no longer delivered), any other 409
 * is a key used by another request. 429 and a failure stored nothing, so a retry goes with the same key.
 */
export type SubmitReturnRequestResult =
  | { status: "ok"; data: ReturnRequest }
  | { status: "invalid"; detail?: string; violations: OrderViolation[] }
  | { status: "conflict"; windowClosed: boolean; detail?: string }
  | { status: "not_found"; detail?: string }
  | { status: "rate_limited"; detail?: string }
  | { status: "unauthorized" | "failed" };

const WINDOW_CLOSED = "tag:piotrp321.github.io,2026:shop/problems/return-request-window-closed";

/**
 * For the browser: submits a return or complaint request through the store's BFF (`/api/account/orders/<id>/return-requests`
 * for the customer, `/api/orders/<id>/return-requests` with the token of a guest). `idempotencyKey` is chosen when the
 * form opens and sent again on a retry, so a repeated click never makes a second request. Never rejects.
 */
export async function submitReturnRequest(
  { orderId, accessToken }: ReturnRequestSubmitter,
  input: ReturnRequestInput,
  idempotencyKey: string,
): Promise<SubmitReturnRequestResult> {
  const path = `${accessToken === undefined ? "/api/account/orders" : "/api/orders"}/${encodeURIComponent(orderId)}/return-requests`;
  try {
    const response = await fetchBff(path, {
      method: "POST",
      credentials: "same-origin",
      cache: "no-store",
      headers: {
        "Content-Type": "application/json",
        "Idempotency-Key": idempotencyKey,
        ...(accessToken === undefined ? {} : { "Order-Access-Token": accessToken }),
      },
      body: JSON.stringify(input),
    });
    const body = (await response.json().catch(() => null)) as { id?: unknown; type?: unknown; detail?: unknown; violations?: unknown } | null;
    const detail = typeof body?.detail === "string" ? body.detail : undefined;
    switch (response.status) {
      case 200:
      case 201:
        return typeof body?.id === "string" ? { status: "ok", data: body as ReturnRequest } : { status: "failed" };
      case 401:
        return { status: "unauthorized" };
      case 404:
        return { status: "not_found", detail };
      case 409:
        return { status: "conflict", windowClosed: body?.type === WINDOW_CLOSED, detail };
      case 422:
        return { status: "invalid", detail, violations: Array.isArray(body?.violations) ? (body.violations as OrderViolation[]) : [] };
      case 429:
        return { status: "rate_limited", detail };
      default:
        return { status: "failed" };
    }
  } catch {
    return { status: "failed" };
  }
}

/** The checkout form as the browser sends it to `/api/checkout`; a signed-in customer has no `email` (the account's). */
export type PlaceOrderInput = {
  email?: string;
  fullName: string;
  phone: string;
  /** The address of a courier delivery; none with a pickup point. */
  street?: string;
  postalCode?: string;
  city?: string;
  /** The chosen pickup point of a method of the kind `pickup_point` (docs/features/checkout-delivery/spec.md). */
  pickupPointId?: string;
  /** A signed-in customer saves the address in the address book; sent only when true. */
  saveAddress?: boolean;
  /**
   * `totalGross` of the chosen option of `delivery.options` of the cart the customer saw (the goods after the code with
   * the delivery); the API only compares it with the total it computes.
   */
  expectedTotalGross: number;
  /** `methodId` of the delivery option the customer chose; the API checks that it is still available. */
  deliveryMethodId: string;
  /**
   * `variantId` and `quantity` of every line of the summary the customer saw; the API only compares them with the lines
   * of the cart, which the order is placed from.
   */
  expectedLines: components["schemas"]["PlaceGuestOrderRequest"]["expectedLines"];
  /** Code of the payment provider chosen from `GET /api/v1/payment-providers`; the BFF checks it. */
  provider: string;
  /** The discount code the customer applied in the checkout, as typed; the API judges it. Absent without a code. */
  discountCode?: string;
  /**
   * Other details for the invoice than the contact and the address, as typed; the API judges them. Absent when the
   * customer did not ask for other ones, so the request is the one of the time before them.
   */
  billingDetails?: BillingDetailsInput;
  /**
   * The buyer the checkout shows: `"guest"` with the e-mail field, else `buyer` of the session read that gave the address
   * of the account shown. The BFF compares it with the session of the order and never passes it to the API.
   */
  buyer: string;
};

export type BillingDetailsInput = {
  type: "company" | "person";
  name: string;
  /** Only a company has one. */
  nip?: string;
  street: string;
  postalCode: string;
  city: string;
};

export type OrderViolation = NonNullable<components["schemas"]["Problem"]["violations"]>[number];

/** The remembered billing details of the signed-in customer, as the API gives them. */
export type BillingDetails = components["schemas"]["BillingDetailsResponse"];

/** For the browser: the remembered billing details from the store's `/api/account/billing-details`; `not_found` is none. Never rejects. */
export const loadBillingDetails = () => callAccount<BillingDetails>("/api/account/billing-details");

/** How a save of the billing details ended; `detail` and `violations` are the Polish texts of the API. */
export type SaveBillingDetailsResult =
  | { status: "ok"; data: BillingDetails }
  | { status: "invalid"; detail?: string; violations: OrderViolation[] }
  | { status: "unauthorized" | "failed" };

/** For the browser: saves the billing details through the store's `/api/account/billing-details`. Never rejects. */
export async function saveBillingDetails(input: BillingDetailsInput): Promise<SaveBillingDetailsResult> {
  try {
    const response = await fetchBff("/api/account/billing-details", {
      method: "PUT",
      credentials: "same-origin",
      cache: "no-store",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(input),
    });
    const body = (await response.json().catch(() => null)) as { detail?: unknown; violations?: unknown } | null;
    switch (response.status) {
      case 200:
        return body === null ? { status: "failed" } : { status: "ok", data: body as BillingDetails };
      case 401:
        return { status: "unauthorized" };
      case 422:
        return {
          status: "invalid",
          detail: typeof body?.detail === "string" ? body.detail : undefined,
          violations: Array.isArray(body?.violations) ? (body.violations as OrderViolation[]) : [],
        };
      default:
        return { status: "failed" };
    }
  } catch {
    return { status: "failed" };
  }
}

/** For the browser: forgets the billing details through the store's `/api/account/billing-details`. Never rejects. */
export async function removeBillingDetails(): Promise<{ status: "ok" | "unauthorized" | "failed" }> {
  try {
    const response = await fetchBff("/api/account/billing-details", { method: "DELETE", credentials: "same-origin", cache: "no-store" });
    await discardBody(response);
    return { status: response.status === 204 ? "ok" : response.status === 401 ? "unauthorized" : "failed" };
  } catch {
    return { status: "failed" };
  }
}

/** A saved address of the customer and the address book (docs/features/checkout-delivery/spec.md, D2). */
export type SavedAddress = components["schemas"]["AddressResponse"];
export type AddressBook = components["schemas"]["AddressBookResponse"];
export type AddressInput = { fullName: string; phone: string; street: string; postalCode: string; city: string };

/** For the browser: the address book from the store's `/api/account/addresses`, the default address first. Never rejects. */
export const loadAddresses = () => callAccount<AddressBook>("/api/account/addresses");

/** How a change of the address book ended; `detail` and `violations` are the Polish texts of the API. */
export type AddressBookResult =
  | { status: "ok"; data: AddressBook }
  | { status: "invalid" | "conflict" | "not_found"; detail?: string; violations: OrderViolation[] }
  | { status: "unauthorized" }
  | { status: "failed" };

async function changeAddressBook(path: string, method: "POST" | "PUT" | "DELETE", input?: AddressInput): Promise<AddressBookResult> {
  try {
    const response = await fetchBff(path, {
      method,
      credentials: "same-origin",
      cache: "no-store",
      ...(input ? { headers: { "Content-Type": "application/json" }, body: JSON.stringify(input) } : {}),
    });
    const body = (await response.json().catch(() => null)) as { detail?: unknown; violations?: unknown; items?: unknown } | null;
    const problem = {
      detail: typeof body?.detail === "string" ? body.detail : undefined,
      violations: Array.isArray(body?.violations) ? (body.violations as OrderViolation[]) : [],
    };
    switch (response.status) {
      case 200:
      case 201:
        return Array.isArray(body?.items) ? { status: "ok", data: body as AddressBook } : { status: "failed" };
      case 401:
        return { status: "unauthorized" };
      case 404:
        return { status: "not_found", ...problem };
      case 409:
        return { status: "conflict", ...problem };
      case 422:
        return { status: "invalid", ...problem };
      default:
        return { status: "failed" };
    }
  } catch {
    return { status: "failed" };
  }
}

const addressPath = (addressId: string) => `/api/account/addresses/${encodeURIComponent(addressId)}`;

/** For the browser: adds an address (`addressId` null) or changes one. Never rejects. */
export const saveAddress = (addressId: string | null, input: AddressInput) =>
  addressId === null ? changeAddressBook("/api/account/addresses", "POST", input) : changeAddressBook(addressPath(addressId), "PUT", input);

/** For the browser: removes an address. Never rejects. */
export const removeAddress = (addressId: string) => changeAddressBook(addressPath(addressId), "DELETE");

/** For the browser: makes an address the default one. Never rejects. */
export const makeAddressDefault = (addressId: string) => changeAddressBook(`${addressPath(addressId)}/default`, "PUT");

/** A pickup point of the search of the checkout. */
export type PickupPoint = components["schemas"]["PickupPointResponse"];

/** For the browser: the pickup points whose postal code or city begins with `query`. Never rejects. */
export async function searchPickupPoints(query: string): Promise<{ status: "ok"; items: PickupPoint[] } | { status: "invalid"; message: string } | { status: "failed" }> {
  try {
    const response = await fetchBff(`/api/pickup-points?query=${encodeURIComponent(query)}`, { method: "GET", cache: "no-store" });
    const body = (await response.json().catch(() => null)) as { items?: unknown; violations?: unknown } | null;
    if (response.status === 200 && Array.isArray(body?.items)) {
      return { status: "ok", items: body.items as PickupPoint[] };
    }
    if (response.status === 400) {
      const first = Array.isArray(body?.violations) ? (body.violations as OrderViolation[])[0] : undefined;
      return { status: "invalid", message: first?.title ?? "Wpisz co najmniej 2 znaki." };
    }
    return { status: "failed" };
  } catch {
    return { status: "failed" };
  }
}

/** A page of the published reviews of a product with the summary of its ratings, as the API gives it. */
export type ProductReviews = components["schemas"]["ProductReviews"];
export type PublishedReview = components["schemas"]["PublishedReview"];
/** Whether the customer may review a product and their review with its status. */
export type OwnReviewState = components["schemas"]["OwnReviewState"];
export type OwnReview = components["schemas"]["OwnReview"];

/** For the browser: a further page of the published reviews of a product from the store's BFF. Never rejects. */
export async function loadReviewsPage(productId: string, page: number): Promise<{ status: "ok"; data: ProductReviews } | { status: "failed" }> {
  try {
    const response = await fetchBff(`/api/products/${encodeURIComponent(productId)}/reviews?page=${page}`, { method: "GET", cache: "no-store" });
    if (response.status !== 200) {
      await discardBody(response);
      return { status: "failed" };
    }
    return { status: "ok", data: (await response.json()) as ProductReviews };
  } catch {
    return { status: "failed" };
  }
}

/** For the browser: the right of the signed-in customer to review a product and their review. Never rejects. */
export const loadOwnReview = (productId: string) => callAccount<OwnReviewState>(`/api/reviews/${encodeURIComponent(productId)}`);

/** How a write of a review ended; `detail` and `violations` are the Polish texts of the API. */
export type SaveReviewResult =
  | { status: "ok"; data: OwnReview }
  | { status: "invalid"; detail?: string; violations: OrderViolation[] }
  | { status: "refused" | "rate_limited"; detail?: string }
  | { status: "unauthorized" | "failed" };

/** For the browser: writes the review of a product through the store's `/api/reviews/<productId>`. Never rejects. */
export async function saveOwnReview(productId: string, input: { rating: number | null; body: string }): Promise<SaveReviewResult> {
  try {
    const response = await fetchBff(`/api/reviews/${encodeURIComponent(productId)}`, {
      method: "PUT",
      credentials: "same-origin",
      cache: "no-store",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(input),
    });
    const body = (await response.json().catch(() => null)) as { detail?: unknown; violations?: unknown } | null;
    const detail = typeof body?.detail === "string" ? body.detail : undefined;
    switch (response.status) {
      case 200:
      case 201:
        return body === null ? { status: "failed" } : { status: "ok", data: body as OwnReview };
      case 401:
        return { status: "unauthorized" };
      case 409:
        return { status: "refused", detail };
      case 400:
      case 422:
        return { status: "invalid", detail, violations: Array.isArray(body?.violations) ? (body.violations as OrderViolation[]) : [] };
      case 429:
        return { status: "rate_limited", detail };
      default:
        return { status: "failed" };
    }
  } catch {
    return { status: "failed" };
  }
}

/**
 * How a call to the store's `/api/checkout` ended. `detail` and `violations` are the Polish texts of the API. The cause
 * of a conflict is told by the `type` of the problem (`reason`), never by its text.
 */
export type PlaceOrderResult =
  | { status: "ok"; number: string; redirectUrl: string | null }
  | { status: "invalid"; detail?: string; violations: OrderViolation[] }
  | { status: "conflict"; reason: Exclude<OrderConflictReason, "unknown">; detail?: string }
  | { status: "not_found"; detail?: string }
  | { status: "unauthorized" }
  /**
   * 429: the rate limit of the order placement, or with `discountCode` that of the attempts of a discount code (the order
   * would pass without the code); nothing was placed, so a retry goes with the same key.
   */
  | { status: "rate_limited"; discountCode?: true }
  | { status: "failed" };

/**
 * For the browser: places the order of the cart through the store's `/api/checkout`; `ok` carries the page of the
 * provider where the customer pays, or null when the order stands but its payment could not be started.
 * `idempotencyKey` is chosen by the checkout page and sent again on a retry, so a repeated request never places a second order. Never rejects.
 */
export async function placeOrder(input: PlaceOrderInput, idempotencyKey: string): Promise<PlaceOrderResult> {
  try {
    const response = await fetchBff("/api/checkout", {
      method: "POST",
      credentials: "same-origin",
      cache: "no-store",
      headers: { "Content-Type": "application/json", "Idempotency-Key": idempotencyKey },
      body: JSON.stringify(input),
    });
    const body = (await response.json().catch(() => null)) as {
      number?: unknown;
      redirectUrl?: unknown;
      type?: unknown;
      detail?: unknown;
      violations?: unknown;
    } | null;
    const detail = typeof body?.detail === "string" ? body.detail : undefined;
    // The refusals of the checkout BFF are problems (RFC 9457) by their media type.
    const problem = response.headers.get("content-type")?.split(";")[0]?.trim() === "application/problem+json";
    if (response.ok) {
      return typeof body?.number === "string"
        ? { status: "ok", number: body.number, redirectUrl: typeof body.redirectUrl === "string" ? body.redirectUrl : null }
        : { status: "failed" };
    }
    switch (response.status) {
      case 401:
        return problem ? { status: "unauthorized" } : { status: "failed" };
      // A refusal is told by the contract of the BFF, not by its status alone (docs/features/kasa-fixes/spec.md, K14): the
      // BFF answers a refusal as a problem, and a 409 with a `type` it knows. Any other answer did not come from it (a
      // proxy, an ingress) and proves nothing about the order: an uncertain result.
      case 404:
        return problem ? { status: "not_found", detail } : { status: "failed" };
      case 409: {
        const reason = conflictReason(body?.type);
        return !problem || reason === "unknown" ? { status: "failed" } : { status: "conflict", reason, detail };
      }
      case 422:
        return problem
          ? { status: "invalid", detail, violations: Array.isArray(body?.violations) ? (body.violations as OrderViolation[]) : [] }
          : { status: "failed" };
      case 429:
        if (!problem) return { status: "failed" };
        return body?.type === DISCOUNT_CODE_ATTEMPTS_TYPE ? { status: "rate_limited", discountCode: true } : { status: "rate_limited" };
      default:
        return { status: "failed" };
    }
  } catch {
    return { status: "failed" };
  }
}


/**
 * How a call to the store's `/api/checkout/payment` ended. `redirectUrl` is the page of the provider; it is null when
 * the API has none to give (the payment is not pending any more), and then the status is to be read again.
 */
export type StartPaymentResult =
  | { status: "ok"; redirectUrl: string | null }
  | { status: "conflict"; reason: PaymentConflictReason; detail?: string }
  | { status: "invalid"; detail?: string; violations: OrderViolation[] }
  | { status: "not_found"; detail?: string }
  | { status: "unauthorized" }
  /** 429: the rate limit of the payment starts; nothing was started, so a retry goes with the same key. */
  | { status: "rate_limited" }
  | { status: "failed" };

/**
 * For the browser: starts a payment of the order just placed at `provider` through the store's `/api/checkout/payment`.
 * `idempotencyKey` is new for every attempt and every change of provider and sent again on a retry of an uncertain
 * result, so a repeated request never starts a second payment. Never rejects.
 */
export async function startPayment(provider: string, idempotencyKey: string): Promise<StartPaymentResult> {
  try {
    const response = await fetchBff("/api/checkout/payment", {
      method: "POST",
      credentials: "same-origin",
      cache: "no-store",
      headers: { "Content-Type": "application/json", "Idempotency-Key": idempotencyKey },
      body: JSON.stringify({ provider }),
    });
    const body = (await response.json().catch(() => null)) as { redirectUrl?: unknown; type?: unknown; detail?: unknown; violations?: unknown } | null;
    const detail = typeof body?.detail === "string" ? body.detail : undefined;
    if (response.ok) {
      return { status: "ok", redirectUrl: typeof body?.redirectUrl === "string" ? body.redirectUrl : null };
    }
    switch (response.status) {
      case 401:
        return { status: "unauthorized" };
      case 404:
        return { status: "not_found", detail };
      case 409:
        return { status: "conflict", reason: paymentConflictReason(body?.type), detail };
      case 422:
        return { status: "invalid", detail, violations: Array.isArray(body?.violations) ? (body.violations as OrderViolation[]) : [] };
      case 429:
        return { status: "rate_limited" };
      default:
        return { status: "failed" };
    }
  } catch {
    return { status: "failed" };
  }
}

export type PaymentStatusView = components["schemas"]["PaymentStatusView"];

export type PaymentStatusReadResult =
  | { status: "ok"; data: PaymentStatusView }
  | { status: "not_found" }
  | { status: "unauthorized" }
  | { status: "failed" };

/** For the browser: the payment status of the order just placed, from the store's `/api/checkout/payment`. Never rejects. */
export async function getPaymentStatus(): Promise<PaymentStatusReadResult> {
  try {
    const response = await fetchBff("/api/checkout/payment", { method: "GET", credentials: "same-origin", cache: "no-store" });
    switch (response.status) {
      case 200: {
        const data = (await response.json().catch(() => null)) as PaymentStatusView | null;
        return typeof data?.orderNumber === "string" ? { status: "ok", data } : { status: "failed" };
      }
      case 401:
        return { status: "unauthorized" };
      case 404:
        return { status: "not_found" };
      default:
        return { status: "failed" };
    }
  } catch {
    return { status: "failed" };
  }
}

/** The favourites of a customer: product ids, the newest first (docs/features/wishlist/spec.md). */
export type WishlistResult = { status: "ok"; productIds: string[] } | { status: "limit"; detail?: string } | { status: "unauthorized" | "failed" };

/** For the browser: a call of the favourites of the account on the store's `/api/account/wishlist`. Never rejects. */
async function callWishlist(path: string, method: "GET" | "PUT" | "DELETE" | "POST", body?: unknown): Promise<WishlistResult> {
  try {
    const response = await fetchBff(path, {
      method,
      credentials: "same-origin",
      cache: "no-store",
      ...(body === undefined ? {} : { headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) }),
    });
    const answer = (await response.json().catch(() => null)) as { productIds?: unknown; detail?: unknown } | null;
    switch (response.status) {
      case 200:
        return Array.isArray(answer?.productIds) ? { status: "ok", productIds: answer.productIds as string[] } : { status: "failed" };
      case 401:
        return { status: "unauthorized" };
      case 409:
        return { status: "limit", detail: typeof answer?.detail === "string" ? answer.detail : undefined };
      default:
        return { status: "failed" };
    }
  } catch {
    return { status: "failed" };
  }
}

const wishlistPath = (productId: string) => `/api/account/wishlist/${encodeURIComponent(productId)}`;

export const loadAccountWishlist = () => callWishlist("/api/account/wishlist", "GET");
export const addToAccountWishlist = (productId: string) => callWishlist(wishlistPath(productId), "PUT");
export const removeFromAccountWishlist = (productId: string) => callWishlist(wishlistPath(productId), "DELETE");
export const mergeAccountWishlist = (productIds: string[]) => callWishlist("/api/account/wishlist/merge", "POST", { productIds });

/** A product of the page of favourites: its tile and its offer, both from the API. */
export type WishlistProduct = {
  product: components["schemas"]["ProductListItem"];
  offer: components["schemas"]["ProductOfferResponse"];
};

/** For the browser: the tiles and offers of up to 48 products (`/api/wishlist/products`), no session. Never rejects. */
export async function loadWishlistProducts(productIds: string[]): Promise<{ status: "ok"; items: WishlistProduct[] } | { status: "failed" }> {
  try {
    const query = productIds.map((id) => `productId=${encodeURIComponent(id)}`).join("&");
    const response = await fetchBff(`/api/wishlist/products?${query}`, { credentials: "same-origin", cache: "no-store" });
    const answer = (await response.json().catch(() => null)) as { items?: unknown } | null;
    return response.status === 200 && Array.isArray(answer?.items) ? { status: "ok", items: answer.items as WishlistProduct[] } : { status: "failed" };
  } catch {
    return { status: "failed" };
  }
}
