import { afterEach, beforeEach, describe, expect, it, onTestFinished, vi } from "vitest";
import {
  addCartItem,
  BROWSER_TIMEOUT_MS,
  CATALOG_READ_TIMEOUT_MS,
  changeCartItemQuantity,
  createApiClient,
  createCatalogClient,
  getPaymentStatus,
  loadAccountSession,
  loadCart,
  loadCustomerOrder,
  loadCustomerOrders,
  loadGuestOrder,
  loadSearchSuggestions,
  loadCartSummary,
  loadSiteSwitches,
  placeOrder,
  removeCartItem,
  startPayment,
} from "./client";

// Node has its own navigator.locks; every test decides whether the browser has Web Locks API. By default it has not.
beforeEach(() => {
  vi.stubGlobal("navigator", {});
});

afterEach(() => {
  vi.unstubAllGlobals();
});

const stubFetch = (implementation: () => Promise<Response>) => {
  const fetch = vi.fn(implementation);
  vi.stubGlobal("fetch", fetch);
  return fetch;
};

describe("loadAccountSession", () => {
  it("asks the store's own /auth/session, same origin and uncached", async () => {
    const fetch = stubFetch(async () => Response.json({ name: "Jan", email: "jan.kowalski@example.com" }));

    expect(await loadAccountSession()).toEqual({ status: "ok", session: { name: "Jan", email: "jan.kowalski@example.com" } });
    expect(fetch).toHaveBeenCalledWith("/auth/session", { signal: expect.any(AbortSignal), credentials: "same-origin", cache: "no-store" });
  });

  it("passes null through as signed out", async () => {
    stubFetch(async () => Response.json(null));
    expect(await loadAccountSession()).toEqual({ status: "ok", session: null });
  });

  it("reports an error status as unavailable", async () => {
    stubFetch(async () => Response.json(null, { status: 503 }));
    expect(await loadAccountSession()).toEqual({ status: "unavailable" });
  });

  it("reports a network error as unavailable", async () => {
    stubFetch(async () => {
      throw new TypeError("Failed to fetch");
    });
    expect(await loadAccountSession()).toEqual({ status: "unavailable" });
  });
});

describe("loadSiteSwitches", () => {
  const DEFAULTS = { demoNotice: false, customerAccounts: true, sentry: null };
  const sentry = { dsn: "https://public@o1.ingest.de.sentry.io/2", environment: "demo", release: "abc123" };

  it("asks the store's own /api/site, same origin, and lets the browser keep the answer", async () => {
    const fetch = stubFetch(async () => Response.json({ demoNotice: true, customerAccounts: false, sentry: null }));

    expect(await loadSiteSwitches()).toEqual({ demoNotice: true, customerAccounts: false, sentry: null });
    expect(fetch).toHaveBeenCalledWith("/api/site", { signal: expect.any(AbortSignal), credentials: "same-origin" });
  });

  it("gives the defaults for an error status", async () => {
    stubFetch(async () => Response.json({ demoNotice: true, customerAccounts: false, sentry }, { status: 503 }));
    expect(await loadSiteSwitches()).toEqual(DEFAULTS);
  });

  it("gives the defaults for a body that is not JSON", async () => {
    stubFetch(async () => new Response("<html>", { status: 200 }));
    expect(await loadSiteSwitches()).toEqual(DEFAULTS);
  });

  it("takes the default of every switch that is missing or not a boolean", async () => {
    stubFetch(async () => Response.json({ demoNotice: "true" }));
    expect(await loadSiteSwitches()).toEqual(DEFAULTS);
    stubFetch(async () => Response.json(null));
    expect(await loadSiteSwitches()).toEqual(DEFAULTS);
    stubFetch(async () => Response.json({ demoNotice: true }));
    expect(await loadSiteSwitches()).toEqual({ demoNotice: true, customerAccounts: true, sentry: null });
  });

  it("gives the configuration of Sentry for the browser", async () => {
    stubFetch(async () => Response.json({ demoNotice: false, customerAccounts: true, sentry }));
    expect(await loadSiteSwitches()).toEqual({ demoNotice: false, customerAccounts: true, sentry });
    stubFetch(async () => Response.json({ demoNotice: false, customerAccounts: true, sentry: { dsn: sentry.dsn, environment: null, release: null } }));
    expect((await loadSiteSwitches()).sentry).toEqual({ dsn: sentry.dsn, environment: null, release: null });
  });

  it.each([
    ["missing", undefined],
    ["not an object", "https://public@o1.ingest.de.sentry.io/2"],
    ["without a DSN", { environment: "demo", release: "abc123" }],
    ["with an empty DSN", { dsn: "", environment: null, release: null }],
    ["with a DSN that is not a string", { dsn: 1, environment: null, release: null }],
    ["with an environment that is not a string", { dsn: sentry.dsn, environment: 1, release: null }],
    ["with a release that is not a string", { dsn: sentry.dsn, environment: null, release: false }],
  ])("has no configuration of Sentry when it is %s", async (_name, value) => {
    stubFetch(async () => Response.json({ demoNotice: true, customerAccounts: true, sentry: value }));
    expect(await loadSiteSwitches()).toEqual({ demoNotice: true, customerAccounts: true, sentry: null });
  });
});

describe("the cart calls", () => {
  const cart = { id: null, lines: [], totals: { gross: 0, currency: "PLN", itemCount: 0 }, hasExcludedLines: false };
  const PRODUCT = "00000000-0000-4000-8000-000000000001";

  it("loads the cart from the store's own /api/cart, same origin and uncached", async () => {
    const fetch = stubFetch(async () => Response.json(cart));

    expect(await loadCart()).toEqual({ status: "ok", data: cart });
    expect(fetch).toHaveBeenCalledWith("/api/cart", { signal: expect.any(AbortSignal), method: "GET", credentials: "same-origin", cache: "no-store" });
  });

  it("loads the cart with the discount code of the checkout, encoded", async () => {
    const fetch = stubFetch(async () => Response.json(cart));

    expect(await loadCart("WITAJ 10&x=1")).toEqual({ status: "ok", data: cart });
    expect(fetch).toHaveBeenCalledWith("/api/cart?discountCode=WITAJ%2010%26x%3D1", { signal: expect.any(AbortSignal),
      method: "GET",
      credentials: "same-origin",
      cache: "no-store",
    });
  });

  it("does not throw on a code with a lone surrogate: the request goes with U+FFFD and the promise is kept", async () => {
    const fetch = stubFetch(async () => Response.json(cart));

    expect(await loadCart("AB\uD800")).toEqual({ status: "ok", data: cart });
    expect(fetch).toHaveBeenCalledWith("/api/cart?discountCode=AB%EF%BF%BD", { signal: expect.any(AbortSignal),
      method: "GET",
      credentials: "same-origin",
      cache: "no-store",
    });
  });

  it("maps the 400 of a code that is refused to invalid with the Polish detail", async () => {
    stubFetch(async () => Response.json({ detail: "Kod rabatowy może mieć najwyżej 64 znaki." }, { status: 400 }));

    expect(await loadCart("A".repeat(65))).toEqual({ status: "invalid", detail: "Kod rabatowy może mieć najwyżej 64 znaki." });
  });

  it.each([
    ["a read with a code", () => loadCart("ABC")],
    ["an addition", () => addCartItem(PRODUCT, 1)],
    ["a change", () => changeCartItemQuantity(PRODUCT, 2)],
    ["a removal", () => removeCartItem(PRODUCT)],
  ])("maps a 429 of %s to rate_limited", async (_name, call) => {
    stubFetch(async () => Response.json({ detail: "Zbyt wiele prób. Spróbuj ponownie za kilka minut." }, { status: 429, headers: { "Retry-After": "60" } }));

    expect(await call()).toEqual({ status: "rate_limited" });
  });

  it("loads the summary from /api/cart/summary", async () => {
    const fetch = stubFetch(async () => Response.json({ itemCount: 3, notice: null }));

    expect(await loadCartSummary()).toEqual({ status: "ok", data: { itemCount: 3, notice: null } });
    expect(fetch).toHaveBeenCalledWith("/api/cart/summary", { signal: expect.any(AbortSignal), method: "GET", credentials: "same-origin", cache: "no-store" });
  });

  it("adds a product with a JSON body", async () => {
    const fetch = stubFetch(async () => Response.json(cart));

    expect(await addCartItem(PRODUCT, 1)).toEqual({ status: "ok", data: cart });
    expect(fetch).toHaveBeenCalledWith("/api/cart/items", { signal: expect.any(AbortSignal),
      method: "POST",
      credentials: "same-origin",
      cache: "no-store",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ variantId: PRODUCT, quantity: 1 }),
    });
  });

  it("changes a quantity with PATCH", async () => {
    const fetch = stubFetch(async () => Response.json(cart));

    await changeCartItemQuantity(PRODUCT, 3);
    expect(fetch).toHaveBeenCalledWith(`/api/cart/items/${PRODUCT}`, { signal: expect.any(AbortSignal),
      method: "PATCH",
      credentials: "same-origin",
      cache: "no-store",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ quantity: 3 }),
    });
  });

  it("removes a line with DELETE", async () => {
    const fetch = stubFetch(async () => Response.json(cart));

    await removeCartItem(PRODUCT);
    expect(fetch).toHaveBeenCalledWith(`/api/cart/items/${PRODUCT}`, { signal: expect.any(AbortSignal), method: "DELETE", credentials: "same-origin", cache: "no-store" });
  });

  it.each([
    [409, { detail: "Nie mamy tylu sztuk tego produktu." }, { status: "conflict", detail: "Nie mamy tylu sztuk tego produktu." }],
    [404, { detail: "Produkt nie jest już dostępny." }, { status: "not_found", detail: "Produkt nie jest już dostępny." }],
    [404, {}, { status: "not_found", detail: undefined }],
    [401, {}, { status: "unauthorized" }],
    [403, {}, { status: "failed" }],
    [422, { detail: "x" }, { status: "failed" }],
    [503, {}, { status: "failed" }],
  ])("maps a %s with %j to %j", async (status, body, expected) => {
    stubFetch(async () => Response.json(body, { status }));

    expect(await addCartItem(PRODUCT, 1)).toEqual(expected);
  });

  it("reports a network error as failed", async () => {
    stubFetch(async () => {
      throw new TypeError("Failed to fetch");
    });

    expect(await loadCart()).toEqual({ status: "failed" });
  });

  it("reports a body that is not JSON as failed", async () => {
    stubFetch(async () => new Response("<html>", { status: 200 }));

    expect(await loadCart()).toEqual({ status: "failed" });
  });
});

type LockCallback = (lock: { name: string; mode: string }) => Promise<unknown>;

/**
 * A stand-in for navigator.locks: one exclusive lock per name, granted in the order of the requests, like the browser
 * does across all tabs of an origin. `held` is the name of the lock held right now.
 */
const lockManagerDouble = () => {
  const tails = new Map<string, Promise<unknown>>();
  const state = { held: null as string | null };
  const request = vi.fn((name: string, options: { mode?: string }, callback: LockCallback) => {
    const run = (tails.get(name) ?? Promise.resolve()).then(async () => {
      state.held = name;
      try {
        return await callback({ name, mode: options.mode ?? "exclusive" });
      } finally {
        state.held = null;
      }
    });
    tails.set(name, run.catch(() => undefined));
    return run;
  });
  vi.stubGlobal("navigator", { locks: { request } });
  return { request, state };
};

const gatedFetch = () => {
  const gates: Array<(response: Response | Error) => void> = [];
  const fetch = vi.fn(
    () =>
      new Promise<Response>((resolve, reject) => {
        gates.push((response) => (response instanceof Error ? reject(response) : resolve(response)));
      }),
  );
  vi.stubGlobal("fetch", fetch);
  return { fetch, gates };
};

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

describe.each([
  ["with Web Locks API", () => void lockManagerDouble()],
  ["without Web Locks API", () => vi.stubGlobal("navigator", {})],
])("writes to the cart from the browser %s", (_, setUpLocks) => {
  const PRODUCT = "00000000-0000-4000-8000-000000000001";
  const OTHER = "22222222-2222-4222-8222-222222222222";

  beforeEach(() => {
    setUpLocks();
  });

  it("starts the next write only after the previous one has finished", async () => {
    const { fetch, gates } = gatedFetch();

    const first = addCartItem(PRODUCT, 1);
    const second = addCartItem(OTHER, 1);
    await flush();
    expect(fetch).toHaveBeenCalledTimes(1);

    gates[0](Response.json({ id: "cart" }));
    expect(await first).toEqual({ status: "ok", data: { id: "cart" } });
    await flush();
    expect(fetch).toHaveBeenCalledTimes(2);

    gates[1](Response.json({ id: "cart" }));
    expect(await second).toEqual({ status: "ok", data: { id: "cart" } });
  });

  it("queues changes and removals behind the writes before them", async () => {
    const { fetch, gates } = gatedFetch();

    const results = [addCartItem(PRODUCT, 1), changeCartItemQuantity(PRODUCT, 2), removeCartItem(PRODUCT)];
    for (let i = 0; i < 3; i++) {
      await flush();
      expect(fetch).toHaveBeenCalledTimes(i + 1);
      gates[i](Response.json({ id: "cart" }));
    }
    await Promise.all(results);
  });

  it.each([
    ["a network error", new TypeError("Failed to fetch")],
    ["an HTTP error", Response.json({}, { status: 503 })],
  ])("starts the next write after %s", async (_, failure) => {
    const { fetch, gates } = gatedFetch();

    const first = addCartItem(PRODUCT, 1);
    const second = addCartItem(OTHER, 1);
    await flush();
    gates[0](failure);
    expect(await first).toEqual({ status: "failed" });
    await flush();
    expect(fetch).toHaveBeenCalledTimes(2);

    gates[1](Response.json({ id: "cart" }));
    expect(await second).toEqual({ status: "ok", data: { id: "cart" } });
  });

  it("does not queue reads behind a write", async () => {
    const { fetch, gates } = gatedFetch();

    const write = addCartItem(PRODUCT, 1);
    void loadCart();
    void loadCartSummary();
    await flush();

    expect(fetch).toHaveBeenCalledTimes(3);
    gates.forEach((gate) => gate(Response.json({ id: "cart" })));
    await write;
  });
});

describe("the lock across the tabs of the browser", () => {
  const PRODUCT = "00000000-0000-4000-8000-000000000001";
  const OTHER = "22222222-2222-4222-8222-222222222222";
  const cart = { id: "cart" };

  it("runs every write inside an exclusive request of one lock name", async () => {
    const { request, state } = lockManagerDouble();
    const heldAtFetch: Array<string | null> = [];
    stubFetch(async () => {
      heldAtFetch.push(state.held);
      return Response.json(cart);
    });

    await Promise.all([addCartItem(PRODUCT, 1), changeCartItemQuantity(PRODUCT, 2), removeCartItem(OTHER)]);

    expect(request).toHaveBeenCalledTimes(3);
    const names = new Set(request.mock.calls.map(([name]) => name));
    expect(names.size).toBe(1);
    const [name] = names;
    expect(name).not.toBe("");
    request.mock.calls.forEach(([, options]) => expect(options).toEqual({ mode: "exclusive" }));
    expect(heldAtFetch).toEqual([name, name, name]);
  });

  it("does not take the lock for reads", async () => {
    const { request, state } = lockManagerDouble();
    const heldAtFetch: Array<string | null> = [];
    stubFetch(async () => {
      heldAtFetch.push(state.held);
      return Response.json(cart);
    });

    await loadCart();
    await loadCartSummary();

    expect(request).not.toHaveBeenCalled();
    expect(heldAtFetch).toEqual([null, null]);
  });

  it("waits with a write while another tab holds the lock", async () => {
    const { request } = lockManagerDouble();
    const fetch = stubFetch(async () => Response.json(cart));
    // The first write of this tab learns the lock name; then another tab takes the same lock and keeps it.
    await addCartItem(PRODUCT, 1);
    expect(request).toHaveBeenCalledTimes(1);
    const [name] = request.mock.calls[0];
    let releaseOtherTab = () => {};
    void navigator.locks.request(name, { mode: "exclusive" }, () => new Promise<void>((resolve) => (releaseOtherTab = resolve)));

    const write = addCartItem(OTHER, 1);
    await flush();
    expect(fetch).toHaveBeenCalledTimes(1);

    releaseOtherTab();
    expect(await write).toEqual({ status: "ok", data: cart });
    expect(fetch).toHaveBeenCalledTimes(2);
  });

  it("reports a rejected lock request as failed without calling the store, and goes on with the next write", async () => {
    const { request } = lockManagerDouble();
    request.mockImplementationOnce(() => Promise.reject(new DOMException("The request is not allowed.", "SecurityError")));
    const fetch = stubFetch(async () => Response.json(cart));

    const first = addCartItem(PRODUCT, 1);
    const second = addCartItem(OTHER, 1);

    expect(await first).toEqual({ status: "failed" });
    expect(await second).toEqual({ status: "ok", data: cart });
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(fetch).toHaveBeenCalledWith("/api/cart/items", expect.objectContaining({ body: JSON.stringify({ variantId: OTHER, quantity: 1 }) }));
  });

  it("reports a lock request that throws at once as failed without calling the store", async () => {
    const { request } = lockManagerDouble();
    request.mockImplementationOnce(() => {
      throw new DOMException("The request is not allowed.", "SecurityError");
    });
    const fetch = stubFetch(async () => Response.json(cart));

    expect(await addCartItem(PRODUCT, 1)).toEqual({ status: "failed" });
    expect(fetch).not.toHaveBeenCalled();
  });
});

/** An answer of the checkout BFF to a refusal: a problem by its media type (RFC 9457). */
function problemResponse(body: unknown, status: number): Response {
  const response = Response.json(body, { status });
  if (status >= 400) response.headers.set("Content-Type", "application/problem+json");
  return response;
}

describe("placeOrder", () => {
  const KEY = "5f0c3c1e-8d7a-4b55-9b0a-0e8e3c1d2a11";
  const input = {
    email: "anna.nowak@example.com",
    fullName: "Anna Nowak",
    phone: "600 100 200",
    street: "ul. Długa 5/3",
    postalCode: "00-950",
    city: "Warszawa",
    expectedTotalGross: 39998,
    provider: "demo-transfer",
    deliveryMethodId: "00000000-0000-4000-8000-0000000000d1",
    expectedLines: [{ variantId: "00000000-0000-4000-8000-00000000000a", quantity: 2 }],
    buyer: "guest",
  };
  const REDIRECT_URL = "http://localhost:8000/payment-simulator/demo-transfer/pay/7d3f0a8e-4a1b-4c55-9f1e-2b3c4d5e6f70";

  it("posts the form as JSON to the store's own /api/checkout with the Idempotency-Key, same origin and uncached", async () => {
    const fetch = stubFetch(async () => Response.json({ number: "R-100001", redirectUrl: REDIRECT_URL }, { status: 201 }));

    expect(await placeOrder(input, KEY)).toEqual({ status: "ok", number: "R-100001", redirectUrl: REDIRECT_URL });
    expect(fetch).toHaveBeenCalledWith("/api/checkout", { signal: expect.any(AbortSignal),
      method: "POST",
      credentials: "same-origin",
      cache: "no-store",
      headers: { "Content-Type": "application/json", "Idempotency-Key": KEY },
      body: JSON.stringify(input),
    });
  });

  it("takes a repeated request (200) as placed", async () => {
    stubFetch(async () => Response.json({ number: "R-100001", redirectUrl: REDIRECT_URL }));
    expect(await placeOrder(input, KEY)).toEqual({ status: "ok", number: "R-100001", redirectUrl: REDIRECT_URL });
  });

  it.each([
    ["null", { number: "R-100001", redirectUrl: null }],
    ["missing", { number: "R-100001" }],
    ["not a string", { number: "R-100001", redirectUrl: 5 }],
  ])("takes an order whose payment did not start (address %s) as placed, without an address", async (_name, body) => {
    stubFetch(async () => Response.json(body, { status: 201 }));
    expect(await placeOrder(input, KEY)).toEqual({ status: "ok", number: "R-100001", redirectUrl: null });
  });

  const PROBLEMS = "tag:piotrp321.github.io,2026:shop/problems/";
  const violations = [{ propertyPath: "phone", title: "Podaj 9-cyfrowy numer telefonu." }];

  it.each([
    [422, { violations }, { status: "invalid", detail: undefined, violations }],
    [422, { detail: "Nieprawidłowe dane." }, { status: "invalid", detail: "Nieprawidłowe dane.", violations: [] }],
    [409, { type: `${PROBLEMS}cart-empty`, detail: "Koszyk jest pusty." }, { status: "conflict", reason: "cart_empty", detail: "Koszyk jest pusty." }],
    [409, { type: `${PROBLEMS}guest-order-too-large`, detail: "x" }, { status: "conflict", reason: "guest_order_too_large", detail: "x" }],
    [409, { type: `${PROBLEMS}cart-not-orderable`, detail: "x" }, { status: "conflict", reason: "cart_not_orderable", detail: "x" }],
    [409, { type: `${PROBLEMS}insufficient-stock-for-order`, detail: "x" }, { status: "conflict", reason: "insufficient_stock", detail: "x" }],
    [409, { type: `${PROBLEMS}order-total-changed`, detail: "x" }, { status: "conflict", reason: "total_changed", detail: "x" }],
    [409, { type: `${PROBLEMS}cart-changed`, detail: "x" }, { status: "conflict", reason: "cart_changed", detail: "x" }],
    [409, { type: `${PROBLEMS}idempotency-key-reused`, detail: "x" }, { status: "conflict", reason: "key_reused", detail: "x" }],
    [409, { type: `${PROBLEMS}discount-code-invalid`, detail: "x" }, { status: "conflict", reason: "discount_code_rejected", detail: "x" }],
    [409, { type: `${PROBLEMS}discount-code-used-up`, detail: "x" }, { status: "conflict", reason: "discount_code_rejected", detail: "x" }],
    [409, { type: `${PROBLEMS}discount-code-below-minimum`, detail: "x", minimumOrderGross: 30000 }, { status: "conflict", reason: "discount_code_rejected", detail: "x" }],
    [409, { type: `${PROBLEMS}delivery-method-unavailable`, detail: "x" }, { status: "conflict", reason: "delivery_method_unavailable", detail: "x" }],
    // K14: a 409 without a `type` the store knows, and a 404 or 422 without a problem, did not come from the API or the
    // BFF: an uncertain result, retried with the same key.
    [409, { type: "about:blank", detail: "Koszyk jest pusty." }, { status: "failed" }],
    [409, { type: `${PROBLEMS}something-new`, detail: "x" }, { status: "failed" }],
    [409, { type: 42, detail: "x" }, { status: "failed" }],
    [409, { type: "constructor", detail: "x" }, { status: "failed" }],
    [409, { detail: "Koszyk jest pusty." }, { status: "failed" }],
    [409, {}, { status: "failed" }],
    [404, {}, { status: "not_found", detail: undefined }],
    [422, {}, { status: "invalid", detail: undefined, violations: [] }],
    [404, { detail: "Koszyk nie jest już dostępny." }, { status: "not_found", detail: "Koszyk nie jest już dostępny." }],
    [401, {}, { status: "unauthorized" }],
    [403, {}, { status: "failed" }],
    [429, { detail: "Zbyt wiele prób. Spróbuj ponownie za kilka minut." }, { status: "rate_limited" }],
    [429, {}, { status: "rate_limited" }],
    [429, { type: `${PROBLEMS}discount-code-attempts`, detail: "x" }, { status: "rate_limited", discountCode: true }],
    [500, {}, { status: "failed" }],
    [503, {}, { status: "failed" }],
  ])("maps a %s with %j to %j", async (status, body, expected) => {
    stubFetch(async () => problemResponse(body, status));

    expect(await placeOrder(input, KEY)).toEqual(expected);
  });

  it("reports a success without a number as failed", async () => {
    stubFetch(async () => Response.json({}, { status: 201 }));

    expect(await placeOrder(input, KEY)).toEqual({ status: "failed" });
  });

  it.each([
    [404, { detail: "Koszyk nie jest już dostępny." }],
    [409, { type: `${PROBLEMS}insufficient-stock-for-order`, detail: "x" }],
    [422, { violations: [{ propertyPath: "phone", title: "x" }] }],
    [401, {}],
    [429, { detail: "Zbyt wiele prób. Spróbuj ponownie za kilka minut." }],
  ])("reports a %i whose body looks like a problem but whose media type is not one (a proxy) as failed (K14)", async (status, body) => {
    stubFetch(async () => Response.json(body, { status }));
    expect(await placeOrder(input, KEY)).toEqual({ status: "failed" });
  });

  it("reports a refusal that is not a problem (a page of a proxy) as failed", async () => {
    stubFetch(async () => new Response("<html>", { status: 409 }));

    expect(await placeOrder(input, KEY)).toEqual({ status: "failed" });
  });

  it("ends a call to the store that does not answer within 20 s as failed, so the page is not left locked (K1)", async () => {
    // The limit of the browser: a signal that aborts after `BROWSER_TIMEOUT_MS`, here aborted by the test.
    const limit = new AbortController();
    const timeout = vi.spyOn(AbortSignal, "timeout").mockReturnValue(limit.signal);
    onTestFinished(() => timeout.mockRestore());
    // The store never answers; the call ends only when its signal aborts.
    stubFetch(vi.fn((_input: string, init: RequestInit) => new Promise<Response>((_resolve, reject) => init.signal?.addEventListener("abort", () => reject(init.signal?.reason)))) as unknown as () => Promise<Response>);
    let result: unknown = null;
    void placeOrder(input, KEY).then((value) => (result = value));
    await Promise.resolve();
    expect(timeout).toHaveBeenCalledWith(BROWSER_TIMEOUT_MS);
    expect(result).toBeNull();

    limit.abort(new DOMException("The operation was aborted due to timeout", "TimeoutError"));
    await vi.waitFor(() => expect(result).not.toBeNull());
    expect(result).toEqual({ status: "failed" });
  });
});

describe("startPayment", () => {
  const KEY = "5f0c3c1e-8d7a-4b55-9b0a-0e8e3c1d2a11";
  const REDIRECT_URL = "http://localhost:8000/payment-simulator/demo-card/pay/7d3f0a8e-4a1b-4c55-9f1e-2b3c4d5e6f70";
  const PROBLEMS = "tag:piotrp321.github.io,2026:shop/problems/";

  it("posts the provider as JSON to the store's own /api/checkout/payment with the Idempotency-Key, same origin and uncached", async () => {
    const fetch = stubFetch(async () => Response.json({ redirectUrl: REDIRECT_URL }));

    expect(await startPayment("demo-card", KEY)).toEqual({ status: "ok", redirectUrl: REDIRECT_URL });
    expect(fetch).toHaveBeenCalledWith("/api/checkout/payment", { signal: expect.any(AbortSignal),
      method: "POST",
      credentials: "same-origin",
      cache: "no-store",
      headers: { "Content-Type": "application/json", "Idempotency-Key": KEY },
      body: JSON.stringify({ provider: "demo-card" }),
    });
  });

  it.each([
    ["null", { redirectUrl: null }],
    ["missing", {}],
    ["not a string", { redirectUrl: 5 }],
  ])("answers ok without an address when it is %s", async (_name, body) => {
    stubFetch(async () => Response.json(body));
    expect(await startPayment("demo-card", KEY)).toEqual({ status: "ok", redirectUrl: null });
  });

  const violations = [{ propertyPath: "provider", title: "Wybierz sposób płatności." }];

  it.each([
    [409, { type: `${PROBLEMS}order-already-paid`, detail: "x" }, { status: "conflict", reason: "already_paid", detail: "x" }],
    [409, { type: `${PROBLEMS}payment-deadline-passed`, detail: "x" }, { status: "conflict", reason: "deadline_passed", detail: "x" }],
    [409, { type: `${PROBLEMS}payment-in-progress`, detail: "x" }, { status: "conflict", reason: "in_progress", detail: "x" }],
    [409, { type: `${PROBLEMS}payment-idempotency-key-reused`, detail: "x" }, { status: "conflict", reason: "key_reused", detail: "x" }],
    [409, { type: `${PROBLEMS}something-new`, detail: "x" }, { status: "conflict", reason: "unknown", detail: "x" }],
    [409, { type: "constructor", detail: "x" }, { status: "conflict", reason: "unknown", detail: "x" }],
    [409, {}, { status: "conflict", reason: "unknown", detail: undefined }],
    [422, { detail: "Wybierz sposób płatności.", violations }, { status: "invalid", detail: "Wybierz sposób płatności.", violations }],
    [422, { detail: "Nieprawidłowe dane." }, { status: "invalid", detail: "Nieprawidłowe dane.", violations: [] }],
    [404, { detail: "Nie znaleźliśmy zamówienia." }, { status: "not_found", detail: "Nie znaleźliśmy zamówienia." }],
    [401, {}, { status: "unauthorized" }],
    [403, {}, { status: "failed" }],
    [429, { detail: "Zbyt wiele prób. Spróbuj ponownie za kilka minut." }, { status: "rate_limited" }],
    [429, {}, { status: "rate_limited" }],
    [500, {}, { status: "failed" }],
    [503, {}, { status: "failed" }],
  ])("maps a %s with %j to %j", async (status, body, expected) => {
    stubFetch(async () => Response.json(body, { status }));

    expect(await startPayment("demo-card", KEY)).toEqual(expected);
  });

});

describe("getPaymentStatus", () => {
  const view = {
    orderNumber: "R-100001",
    orderStatus: "new",
    paymentDeadline: "2026-11-05T13:00:00+00:00",
    totalGross: 39998,
    currency: "PLN",
    canStartPayment: true,
    latestPayment: null,
  };

  it("reads the store's own /api/checkout/payment, same origin and uncached", async () => {
    const fetch = stubFetch(async () => Response.json(view));

    expect(await getPaymentStatus()).toEqual({ status: "ok", data: view });
    expect(fetch).toHaveBeenCalledWith("/api/checkout/payment", { signal: expect.any(AbortSignal), method: "GET", credentials: "same-origin", cache: "no-store" });
  });

  it.each([
    [404, { detail: "Nie znaleźliśmy zamówienia." }, { status: "not_found" }],
    [401, {}, { status: "unauthorized" }],
    [503, {}, { status: "failed" }],
    [500, {}, { status: "failed" }],
  ])("maps a %s to %j", async (status, body, expected) => {
    stubFetch(async () => Response.json(body, { status }));

    expect(await getPaymentStatus()).toEqual(expected);
  });

  it("reports a success that is not a status as failed", async () => {
    stubFetch(async () => Response.json({ nothing: true }));

    expect(await getPaymentStatus()).toEqual({ status: "failed" });
  });

});

describe("createApiClient", () => {
  it("calls fetch without a Next.js request init, so the response is not tagged or cached by Next", async () => {
    const fetch = vi.fn(async () => Response.json([]));
    const client = createApiClient({ baseUrl: "http://api.test", fetch });

    await client.GET("/api/v1/categories");

    expect(fetch).toHaveBeenCalledTimes(1);
    const calls = fetch.mock.calls as unknown as unknown[][];
    expect((calls[0][0] as Request).url).toBe("http://api.test/api/v1/categories");
    expect(calls[0][1]).toBeUndefined();
  });
});

describe("the order history calls", () => {
  const ORDER = "0199a0b0-0000-7000-8000-0000000000aa";
  const page = { items: [], nextCursor: null };

  it("loads the first page from the store's own /api/account/orders, same origin and uncached", async () => {
    const fetch = stubFetch(async () => Response.json(page));

    expect(await loadCustomerOrders()).toEqual({ status: "ok", data: page });
    expect(fetch).toHaveBeenCalledWith("/api/account/orders", { signal: expect.any(AbortSignal), method: "GET", credentials: "same-origin", cache: "no-store" });
  });

  it("sends the cursor of the next page, encoded", async () => {
    const fetch = stubFetch(async () => Response.json(page));

    await loadCustomerOrders("a+b/c=d");

    expect(fetch).toHaveBeenCalledWith("/api/account/orders?after=a%2Bb%2Fc%3Dd", expect.objectContaining({ method: "GET" }));
  });

  it("loads one order from /api/account/orders/<id>, the id encoded", async () => {
    const fetch = stubFetch(async () => Response.json({ orderId: ORDER }));

    expect(await loadCustomerOrder(ORDER)).toEqual({ status: "ok", data: { orderId: ORDER } });
    expect(fetch).toHaveBeenCalledWith(`/api/account/orders/${ORDER}`, { signal: expect.any(AbortSignal), method: "GET", credentials: "same-origin", cache: "no-store" });
    await loadCustomerOrder("../me");
    expect(fetch).toHaveBeenLastCalledWith("/api/account/orders/..%2Fme", expect.anything());
  });

  it("loads an order of a guest from /api/orders/<id> with its access token in a header, never in the address", async () => {
    const fetch = stubFetch(async () => Response.json({ orderId: ORDER }));

    expect(await loadGuestOrder(ORDER, "token-1")).toEqual({ status: "ok", data: { orderId: ORDER } });
    expect(fetch).toHaveBeenCalledWith(`/api/orders/${ORDER}`, { signal: expect.any(AbortSignal),
      method: "GET",
      credentials: "same-origin",
      cache: "no-store",
      headers: { "Order-Access-Token": "token-1" },
    });
  });

  it.each([
    [401, { status: "unauthorized" }],
    [404, { status: "not_found" }],
    [400, { status: "failed" }],
    [503, { status: "failed" }],
    [500, { status: "failed" }],
  ])("reports %s as %j", async (code, expected) => {
    stubFetch(async () => Response.json({}, { status: code }));

    expect(await loadCustomerOrders()).toEqual(expected);
    expect(await loadCustomerOrder(ORDER)).toEqual(expected);
  });

  it("reports a network error and a body that is not JSON as failed", async () => {
    stubFetch(async () => {
      throw new TypeError("Failed to fetch");
    });
    expect(await loadCustomerOrders()).toEqual({ status: "failed" });

    stubFetch(async () => new Response("<html>", { status: 200 }));
    expect(await loadCustomerOrder(ORDER)).toEqual({ status: "failed" });
  });
});

describe("createApiClient with a limit of time", () => {
  it("aborts a request that does not answer within the limit with a TimeoutError", async () => {
    // The fake API never answers; it only ends when the signal of the request aborts.
    stubFetch(vi.fn((input: Request) => new Promise<Response>((_resolve, reject) => input.signal.addEventListener("abort", () => reject(input.signal.reason)))) as unknown as () => Promise<Response>);
    const started = Date.now();
    const call = createApiClient({ baseUrl: "http://catalog.test", timeoutMs: 50 }).GET("/api/v1/categories");
    await expect(call).rejects.toMatchObject({ name: "TimeoutError" });
    expect(Date.now() - started).toBeLessThan(2000);
  });

  it("counts the limit for every request from its own start", async () => {
    stubFetch(async () => new Response("[]", { status: 200, headers: { "Content-Type": "application/json" } }));
    const client = createApiClient({ baseUrl: "http://catalog.test", timeoutMs: 100 });
    await client.GET("/api/v1/categories");
    await new Promise((resolve) => setTimeout(resolve, 150));
    expect((await client.GET("/api/v1/categories")).response.status).toBe(200);
  });

  it("leaves a client without the option with no limit of its own", async () => {
    const fetch = stubFetch(async () => new Response("[]", { status: 200, headers: { "Content-Type": "application/json" } }));
    await createApiClient({ baseUrl: "http://api.test" }).GET("/api/v1/categories");
    const request = (fetch.mock.calls as unknown as [Request][])[0][0];
    expect(request.signal.aborted).toBe(false);
  });
});

describe("createCatalogClient", () => {
  it("asks for an uncompressed answer and keeps the limit of time of the catalog reads", async () => {
    const fetch = stubFetch(async () => new Response("[]", { status: 200, headers: { "Content-Type": "application/json" } }));
    const timeout = vi.spyOn(AbortSignal, "timeout");
    await createCatalogClient("http://varnish.test").GET("/api/v1/categories");
    const request = (fetch.mock.calls as unknown as [Request][])[0][0];
    expect(request.headers.get("Accept-Encoding")).toBe("identity");
    expect(request.headers.has("Authorization")).toBe(false);
    expect(timeout).toHaveBeenCalledWith(CATALOG_READ_TIMEOUT_MS);
    timeout.mockRestore();
  });
});

describe("loadSearchSuggestions", () => {
  const ANSWER = { products: [], categories: [{ id: "c", name: "Buty", slug: "buty", path: "bieganie/buty" }] };

  it("asks the store's own route with the encoded phrase and the signal, and returns the answer", async () => {
    const fetch = stubFetch(async () => Response.json(ANSWER));
    const controller = new AbortController();
    expect(await loadSearchSuggestions("żółw & co", controller.signal)).toEqual(ANSWER);
    expect(fetch).toHaveBeenCalledWith("/api/search-suggestions?q=%C5%BC%C3%B3%C5%82w%20%26%20co", { credentials: "same-origin", signal: controller.signal });
  });

  it.each([
    ["an error status", () => Response.json({ detail: "x" }, { status: 503 })],
    ["a body of another shape", () => Response.json({ products: "x" })],
    ["a body that is not JSON", () => new Response("<html>", { status: 200 })],
  ])("is null for %s", async (_name, answer) => {
    stubFetch(async () => answer());
    expect(await loadSearchSuggestions("buty")).toBeNull();
  });

  it("is null for a network failure and for a cancelled request, never rejecting", async () => {
    stubFetch(async () => {
      throw new DOMException("aborted", "AbortError");
    });
    expect(await loadSearchSuggestions("buty")).toBeNull();
  });
});
