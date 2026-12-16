import { NextRequest } from "next/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { getAuthDeps } from "@/auth/deps";
import { sessionData, signedSessionCookie } from "@/auth/test-support";
import { accountTestDeps, ORDER_ID, problem, quiet } from "@/account/test-support";
import { POST } from "./route";

vi.mock("@/auth/deps", () => ({ getAuthDeps: vi.fn() }));

let setup: ReturnType<typeof accountTestDeps>;

beforeEach(() => {
  setup = accountTestDeps();
  vi.mocked(getAuthDeps).mockResolvedValue(setup.deps);
  vi.stubEnv("CLIENT_IP_HEADER", "X-Test-Client-Ip");
  quiet();
});

afterEach(() => vi.unstubAllEnvs());

const API = `/api/v1/me/orders/${ORDER_ID}/return-requests`;
const ORIGIN = "http://localhost:3000";
const KEY = "0199a0b0-0000-7000-8000-00000000c0de";
const INPUT = { kind: "withdrawal", reason: null, description: null, lines: [{ variantId: "00000000-0000-4000-8000-000000000001", quantity: 1 }] };
const REQUEST = {
  id: "0199a0b0-0000-7000-8000-0000000000bb",
  number: "R-100001/1",
  kind: "withdrawal",
  reason: null,
  description: null,
  lines: INPUT.lines,
  status: "submitted",
  submittedAt: "2026-11-15T09:00:00+00:00",
  decidedAt: null,
  rejectionReason: null,
};
const WINDOW_CLOSED = "tag:piotrp321.github.io,2026:shop/problems/return-request-window-closed";

const signedIn = async (accessToken = "access-9") => signedSessionCookie(await setup.deps.sessions.create(sessionData({ accessToken })));

const submit = (body: unknown, headers: Record<string, string>, orderId = ORDER_ID) =>
  POST(
    new NextRequest(`http://0.0.0.0:3000/api/account/orders/${orderId}/return-requests`, {
      method: "POST",
      body: typeof body === "string" ? body : JSON.stringify(body),
      headers: { origin: ORIGIN, "content-type": "application/json", "idempotency-key": KEY, "x-test-client-ip": "203.0.113.7", ...headers },
    }),
    { params: Promise.resolve({ orderId }) },
  );

describe("POST /api/account/orders/[orderId]/return-requests", () => {
  it("passes only the fields of a submission with the key, the token of the session and the client address, and answers the request", async () => {
    const cookie = await signedIn("access-9");
    setup.answer(API, () => Response.json(REQUEST, { status: 201 }), "POST");

    const response = await submit({ ...INPUT, orderId: "other", status: "accepted" }, { cookie });

    expect(response.status).toBe(201);
    expect(await response.json()).toEqual(REQUEST);
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(setup.requests).toEqual([
      { method: "POST", path: API, search: "", authorization: "Bearer access-9", idempotencyKey: KEY, clientIp: "203.0.113.7", body: INPUT },
    ]);
  });

  it("answers 200 for a repeated key, as the API", async () => {
    const cookie = await signedIn();
    setup.answer(API, () => Response.json(REQUEST, { status: 200 }), "POST");

    expect((await submit(INPUT, { cookie })).status).toBe(200);
  });

  it.each([
    ["the time of the kind is over", 409, { type: WINDOW_CLOSED, title: "Conflict", status: 409, detail: "Termin zwrotu minął." }, { type: WINDOW_CLOSED, detail: "Termin zwrotu minął." }],
    [
      "a field breaks its rules",
      422,
      { type: "about:blank", title: "Unprocessable", status: 422, violations: [{ propertyPath: "lines[0].quantity", title: "Za dużo sztuk." }] },
      { type: "about:blank", violations: [{ propertyPath: "lines[0].quantity", title: "Za dużo sztuk." }] },
    ],
  ])("answers the problem when %s with its type, detail and violations only", async (_case, status, body, expected) => {
    const cookie = await signedIn();
    setup.answer(API, () => Response.json(body, { status, headers: { "Content-Type": "application/problem+json" } }), "POST");

    const response = await submit(INPUT, { cookie });

    expect(response.status).toBe(status);
    expect(await response.json()).toEqual(expected);
  });

  it("answers 429 with the detail and Retry-After of the API", async () => {
    const cookie = await signedIn();
    setup.answer(API, () => Response.json({ title: "Too Many Requests", status: 429, detail: "Spróbuj za godzinę." }, { status: 429, headers: { "Retry-After": "3600" } }), "POST");

    const response = await submit(INPUT, { cookie });

    expect(response.status).toBe(429);
    expect(await response.json()).toEqual({ detail: "Spróbuj za godzinę." });
    expect(response.headers.get("retry-after")).toBe("3600");
  });

  it("answers 404 with one text for an order the API does not give the customer", async () => {
    const cookie = await signedIn();
    setup.answer(API, () => problem(404, "Zamówienie nie istnieje."), "POST");

    const response = await submit(INPUT, { cookie });

    expect(response.status).toBe(404);
    expect(await response.json()).toEqual({ detail: "Nie znaleźliśmy zamówienia." });
  });

  it.each([
    ["no session", {}, 401],
    ["another origin", { origin: "http://evil.example" }, 403],
    ["a body that is no JSON", { "content-type": "text/plain" }, 403],
    ["no key", { "idempotency-key": "" }, 400],
    ["a key the API never takes", { "idempotency-key": "a b" }, 400],
  ])("answers %s without asking the API", async (_case, headers, status) => {
    const cookie = status === 401 ? undefined : await signedIn();

    const response = await submit(INPUT, { ...(cookie ? { cookie } : {}), ...headers });

    expect(response.status).toBe(status);
    expect(setup.requests).toEqual([]);
  });

  it("answers 404 for an id that is no UUID without asking the API", async () => {
    const cookie = await signedIn();

    expect((await submit(INPUT, { cookie }, "not-a-uuid")).status).toBe(404);
    expect(setup.requests).toEqual([]);
  });

  it("ends the session when the API refuses its token", async () => {
    const cookie = await signedIn();
    setup.answer(API, () => problem(401), "POST");

    const response = await submit(INPUT, { cookie });

    expect(response.status).toBe(401);
    expect(response.headers.get("set-cookie")).toContain("Max-Age=0");
  });
});
