import { beforeEach, describe, expect, it, vi } from "vitest";
import { sessionData } from "@/auth/test-support";
import { PRESENCE_COOKIE } from "@/auth/presence";
import { CART_COOKIE } from "@/cart/cookies";
import { getCartDeps } from "@/cart/deps";
import {
  cartRequest,
  cartTestDeps,
  emptyView,
  GUEST_CART_ID,
  isCleared,
  mergeAnswer,
  NEW_GUEST_CART_ID,
  problem,
  sessionCookie,
  setCookie,
  signedCartCookie,
  VARIANT_ID,
  viewWithOneLine,
} from "@/cart/test-support";
import { POST as addItem } from "./items/route";
import { GET as readSummary } from "./summary/route";

// Every moment the presence marker (`store_present`) must follow the cookies of the cart and the session it stands for: a
// missing marker next to a cart or a session hides them from the header, a stale one costs one request (docs/features/cart/spec.md).

vi.mock("@/cart/deps", () => ({ getCartDeps: vi.fn() }));

let setup: ReturnType<typeof cartTestDeps>;

beforeEach(() => {
  setup = cartTestDeps();
  vi.mocked(getCartDeps).mockResolvedValue(setup.deps);
  vi.spyOn(console, "error").mockImplementation(() => {});
});

const MARKER = `${PRESENCE_COOKIE}=1`;
const summary = (cookie?: string) => readSummary(cartRequest("GET", "/api/cart/summary", { cookie, presence: false }));
const add = (cookie?: string) => addItem(cartRequest("POST", "/api/cart/items", { cookie, presence: false, body: { variantId: VARIANT_ID, quantity: 1 } }));
const guestSummary = (id = GUEST_CART_ID, itemCount = 2) => setup.answer("GET", `/api/v1/guest-carts/${id}/summary`, () => Response.json({ itemCount }));
const customerSummary = (itemCount = 2) => setup.answer("GET", "/api/v1/me/cart/summary", () => Response.json({ itemCount }));
const marker = (response: Response) => setCookie(response, PRESENCE_COOKIE);
const isSet = (cookie: string | undefined) => cookie !== undefined && cookie.startsWith(`${PRESENCE_COOKIE}=1;`) && !cookie.includes("Max-Age=0");

describe("the presence marker follows the cart and the session", () => {
  it("is set with the first cart of a guest, readable by the page script and for 30 days", async () => {
    setup.answer("POST", "/api/v1/guest-carts", () => Response.json(emptyView(NEW_GUEST_CART_ID), { status: 201 }));
    setup.answer("POST", `/api/v1/guest-carts/${NEW_GUEST_CART_ID}/items`, () => Response.json(viewWithOneLine(NEW_GUEST_CART_ID)));
    const response = await add();

    expect(response.status).toBe(200);
    const cookie = marker(response);
    expect(isSet(cookie)).toBe(true);
    expect(cookie).not.toMatch(/HttpOnly/i);
    expect(cookie).toContain("Path=/");
    expect(cookie).toContain(`Max-Age=${30 * 24 * 60 * 60}`);
    expect(cookie).toMatch(/SameSite=lax/i);
    expect(setCookie(response, CART_COOKIE)).toMatch(/HttpOnly/i);
  });

  it("is set by the first cart request of a browser that has a cart cookie and no marker (the cookies of before the marker)", async () => {
    setup.answer("POST", `/api/v1/guest-carts/${GUEST_CART_ID}/items`, () => Response.json(viewWithOneLine(GUEST_CART_ID)));

    expect(isSet(marker(await add(signedCartCookie(GUEST_CART_ID))))).toBe(true);
  });

  it("is set by a summary that finds a cart or a session without the marker (a second tab, a browser of before the marker)", async () => {
    guestSummary();
    expect(isSet(marker(await summary(signedCartCookie(GUEST_CART_ID))))).toBe(true);

    const id = await setup.deps.sessions.create(sessionData());
    customerSummary();
    expect(isSet(marker(await summary(sessionCookie(id))))).toBe(true);
  });

  it("is left alone by a write when the marker is already there", async () => {
    setup.answer("POST", `/api/v1/guest-carts/${GUEST_CART_ID}/items`, () => Response.json(viewWithOneLine(GUEST_CART_ID)));

    expect(marker(await add(`${signedCartCookie(GUEST_CART_ID)}; ${MARKER}`))).toBeUndefined();
  });

  it("is renewed by every summary while a cart or a session stands", async () => {
    guestSummary();
    expect(isSet(marker(await summary(`${signedCartCookie(GUEST_CART_ID)}; ${MARKER}`)))).toBe(true);

    const id = await setup.deps.sessions.create(sessionData());
    customerSummary();
    expect(isSet(marker(await summary(`${sessionCookie(id)}; ${MARKER}`)))).toBe(true);
  });

  it("is not made for a browser with neither a cart nor a session", async () => {
    const response = await summary();

    expect(marker(response)).toBeUndefined();
    expect(setup.calls).toEqual([]);
  });

  it("is removed by the summary of a browser with neither a cart nor a session (the cart expired, the cookie is gone)", async () => {
    const response = await summary(MARKER);

    expect(isCleared(marker(response))).toBe(true);
    expect(await response.json()).toEqual({ itemCount: 0, notice: null, session: null });
    expect(setup.calls).toEqual([]);
  });

  it("is removed by the summary of a forged cart cookie", async () => {
    const response = await summary(`${CART_COOKIE}=${GUEST_CART_ID}.forged; ${MARKER}`);

    expect(isCleared(marker(response))).toBe(true);
    expect(isCleared(setCookie(response, CART_COOKIE))).toBe(true);
  });

  it("is removed when the API does not know the cart any more", async () => {
    setup.answer("GET", `/api/v1/guest-carts/${GUEST_CART_ID}/summary`, () => problem(404));
    const response = await summary(`${signedCartCookie(GUEST_CART_ID)}; ${MARKER}`);

    expect(isCleared(setCookie(response, CART_COOKIE))).toBe(true);
    expect(isCleared(marker(response))).toBe(true);
  });

  it("is removed when the session ended (401) and the browser has no cart", async () => {
    const id = await setup.deps.sessions.create(sessionData());
    customerSummary();
    setup.deps.fetchMe.mockResolvedValue({ kind: "unauthorized" });
    const response = await summary(`${sessionCookie(id)}; ${MARKER}`);

    expect(response.status).toBe(401);
    expect(isCleared(marker(response))).toBe(true);
  });

  it("stays when the session ended but the browser still has a cart of its own", async () => {
    const id = await setup.deps.sessions.create(sessionData());
    customerSummary();
    setup.deps.fetchMe.mockResolvedValue({ kind: "unauthorized" });
    const response = await summary(`${sessionCookie(id)}; ${signedCartCookie(GUEST_CART_ID)}; ${MARKER}`);

    expect(response.status).toBe(401);
    expect(isCleared(marker(response))).toBe(false);
  });

  it("stays after the guest cart was merged into the cart of the account, which is the session's", async () => {
    const id = await setup.deps.sessions.create(sessionData());
    setup.answer("POST", "/api/v1/me/cart/merge", () => mergeAnswer("merged"));
    customerSummary(3);
    const response = await summary(`${sessionCookie(id)}; ${signedCartCookie(GUEST_CART_ID)}; ${MARKER}`);

    expect(isCleared(setCookie(response, CART_COOKIE))).toBe(true);
    expect(isSet(marker(response))).toBe(true);
  });

  it("is not changed by an answer that stopped half way (503), with or without the marker", async () => {
    setup.answer("GET", `/api/v1/guest-carts/${GUEST_CART_ID}/summary`, () => problem(500));

    const withMarker = await summary(`${signedCartCookie(GUEST_CART_ID)}; ${MARKER}`);
    expect(withMarker.status).toBe(503);
    expect(marker(withMarker)).toBeUndefined();

    const without = await summary(signedCartCookie(GUEST_CART_ID));
    expect(without.status).toBe(503);
    expect(marker(without)).toBeUndefined();
  });
});
