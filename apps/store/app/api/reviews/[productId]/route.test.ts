import { NextRequest } from "next/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { getAuthDeps } from "@/auth/deps";
import { sessionData, signedSessionCookie } from "@/auth/test-support";
import { accountTestDeps, problem, quiet } from "@/account/test-support";
import { GET, PUT } from "./route";

vi.mock("@/auth/deps", () => ({ getAuthDeps: vi.fn() }));

let setup: ReturnType<typeof accountTestDeps>;

beforeEach(() => {
  setup = accountTestDeps();
  vi.mocked(getAuthDeps).mockResolvedValue(setup.deps);
  quiet();
});

afterEach(() => {
  vi.unstubAllEnvs();
});

const PRODUCT = "00000000-0000-4000-8000-000000000001";
const API = `/api/v1/me/reviews/${PRODUCT}`;
const ORIGIN = "http://localhost:3000";
const REVIEW = { rating: 4, body: "Wygodne.", status: "pending", submittedAt: "2026-12-11T10:00:00+00:00" };

const signedIn = async (accessToken = "access-9") => signedSessionCookie(await setup.deps.sessions.create(sessionData({ accessToken })));
const context = (productId = PRODUCT) => ({ params: Promise.resolve({ productId }) });
const url = (productId: string) => `http://0.0.0.0:3000/api/reviews/${productId}`;

const read = (cookie: string, productId = PRODUCT) => GET(new NextRequest(url(productId), { headers: { cookie } }), context(productId));
const write = (body: string, cookie: string, headers: Record<string, string> = {}, productId = PRODUCT) =>
  PUT(new NextRequest(url(productId), { method: "PUT", body, headers: { cookie, origin: ORIGIN, "content-type": "application/json", ...headers } }), context(productId));

describe("GET /api/reviews/[productId]", () => {
  it("answers the right to review and the review of the customer, called with the token of the session, never cached", async () => {
    const cookie = await signedIn("access-9");
    setup.answer(API, () => Response.json({ eligible: true, review: REVIEW }));

    const response = await read(cookie);

    expect(response.status).toBe(200);
    expect(await response.json()).toEqual({ eligible: true, review: REVIEW });
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(setup.requests).toEqual([{ method: "GET", path: API, search: "", authorization: "Bearer access-9" }]);
  });

  it("answers a guest without a session cookie with 204, not an error, and does not ask the API", async () => {
    const response = await read("");

    expect(response.status).toBe(204);
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(setup.requests).toEqual([]);
  });

  it("answers 404 for an id that is no UUID and does not ask the API", async () => {
    const response = await read(await signedIn(), "p1");

    expect(response.status).toBe(404);
    expect(setup.requests).toEqual([]);
  });

  it("answers the generic 503 for a body that is no state of a review", async () => {
    const cookie = await signedIn();
    setup.answer(API, () => Response.json({ eligible: "yes", review: null }));

    expect((await read(cookie)).status).toBe(503);
  });
});

describe("PUT /api/reviews/[productId]", () => {
  it("sends only the rating and the text and answers 201 with the stored review", async () => {
    const cookie = await signedIn("access-9");
    setup.answer(API, () => Response.json(REVIEW, { status: 201 }), "PUT");

    const response = await write(JSON.stringify({ rating: 4, body: "Wygodne.", status: "approved", customerId: "x" }), cookie);

    expect(response.status).toBe(201);
    expect(await response.json()).toEqual(REVIEW);
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(setup.requests).toEqual([{ method: "PUT", path: API, search: "", authorization: "Bearer access-9", body: { rating: 4, body: "Wygodne." } }]);
  });

  it("passes the address of the client to the API, which limits the writes", async () => {
    vi.stubEnv("CLIENT_IP_HEADER", "CF-Connecting-IP");
    const cookie = await signedIn();
    let forwarded: string | null = null;
    setup.answer(API, () => Response.json(REVIEW), "PUT");
    const { api } = setup.deps;
    setup.deps.api = (accessToken) => {
      const client = api(accessToken);
      // After the middleware of the BFF, which comes later: the request as it went.
      client.use({ onResponse: ({ request }) => void (forwarded = request.headers.get("CF-Connecting-IP")) });
      return client;
    };

    expect((await write(JSON.stringify({ rating: 5, body: null }), cookie, { "CF-Connecting-IP": "203.0.113.7" })).status).toBe(200);
    expect(forwarded).toBe("203.0.113.7");
  });

  it("answers 409 with the type and the detail of the API, nothing else of the problem", async () => {
    const cookie = await signedIn();
    const type = "tag:piotrp321.github.io,2026:shop/problems/review-not-allowed";
    setup.answer(API, () => Response.json({ type, title: "Conflict", status: 409, detail: "Opinię wystawia klient po dostarczeniu produktu.", instance: "x" }, { status: 409 }), "PUT");

    const response = await write(JSON.stringify({ rating: 5 }), cookie);

    expect(response.status).toBe(409);
    expect(await response.json()).toEqual({ type, detail: "Opinię wystawia klient po dostarczeniu produktu." });
  });

  it("answers 422 with the detail and the violations of the API", async () => {
    const cookie = await signedIn();
    const violations = [{ propertyPath: "rating", title: "Wybierz ocenę." }];
    setup.answer(API, () => Response.json({ type: "about:blank", title: "Invalid", status: 422, detail: "rating: Wybierz ocenę.", violations }, { status: 422 }), "PUT");

    const response = await write(JSON.stringify({ rating: null }), cookie);

    expect(response.status).toBe(422);
    expect(await response.json()).toEqual({ type: "about:blank", detail: "rating: Wybierz ocenę.", violations });
  });

  it("answers 400 with the detail of the API, not the 503 of an unknown answer", async () => {
    const cookie = await signedIn();
    setup.answer(API, () => Response.json({ type: "about:blank", title: "Bad Request", status: 400, detail: "Żądanie jest nieprawidłowe." }, { status: 400 }), "PUT");

    const response = await write(JSON.stringify({ rating: 5, body: "" }), cookie);

    expect(response.status).toBe(400);
    expect(await response.json()).toEqual({ type: "about:blank", detail: "Żądanie jest nieprawidłowe." });
  });

  it("answers 429 with the detail and the Retry-After of the API", async () => {
    const cookie = await signedIn();
    setup.answer(API, () => Response.json({ title: "Too Many Requests", status: 429, detail: "Za dużo zapisów opinii." }, { status: 429, headers: { "Retry-After": "120" } }), "PUT");

    const response = await write(JSON.stringify({ rating: 5 }), cookie);

    expect(response.status).toBe(429);
    expect(response.headers.get("retry-after")).toBe("120");
    expect(await response.json()).toEqual({ detail: "Za dużo zapisów opinii." });
  });

  it.each([
    ["another origin", { origin: "http://evil.test" }],
    ["a form instead of JSON", { "content-type": "application/x-www-form-urlencoded" }],
  ])("refuses %s with 403 and does not ask the API", async (_name, headers) => {
    const response = await write(JSON.stringify({ rating: 5 }), await signedIn(), headers);

    expect(response.status).toBe(403);
    expect(setup.requests).toEqual([]);
  });

  it("answers 404 for an id that is no UUID and does not ask the API", async () => {
    const response = await write(JSON.stringify({ rating: 5 }), await signedIn(), {}, "../me");

    expect(response.status).toBe(404);
    expect(setup.requests).toEqual([]);
  });

  it("answers 404 when the API does not know the product", async () => {
    const cookie = await signedIn();
    setup.answer(API, () => problem(404, "Not found"), "PUT");

    expect((await write(JSON.stringify({ rating: 5 }), cookie)).status).toBe(404);
  });
});
