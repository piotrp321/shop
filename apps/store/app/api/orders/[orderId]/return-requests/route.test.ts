import { NextRequest } from "next/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { getAuthDeps } from "@/auth/deps";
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

const API = `/api/v1/orders/${ORDER_ID}/return-requests`;
const TOKEN = "dGhpcy1pcy1hLXRva2VuLW9mLXRoZS1ndWVzdC0xMjM";
const KEY = "0199a0b0-0000-7000-8000-00000000c0de";
const INPUT = { kind: "complaint", reason: "damaged", description: "Pęknięta podeszwa.", lines: [{ variantId: "00000000-0000-4000-8000-000000000001", quantity: 2 }] };
const REQUEST = { id: "0199a0b0-0000-7000-8000-0000000000bb", number: "R-100001/1", ...INPUT, status: "submitted", submittedAt: "2026-11-15T09:00:00+00:00", decidedAt: null, rejectionReason: null };
const NOT_FOUND = { detail: "Nie znaleźliśmy zamówienia." };

const submit = (headers: Record<string, string>, orderId = ORDER_ID) =>
  POST(
    new NextRequest(`http://0.0.0.0:3000/api/orders/${orderId}/return-requests`, {
      method: "POST",
      body: JSON.stringify(INPUT),
      headers: {
        origin: "http://localhost:3000",
        "content-type": "application/json",
        "idempotency-key": KEY,
        "order-access-token": TOKEN,
        "x-test-client-ip": "203.0.113.7",
        ...headers,
      },
    }),
    { params: Promise.resolve({ orderId }) },
  );

describe("POST /api/orders/[orderId]/return-requests", () => {
  it("submits with the access token, the key and the client address, without a token of a session", async () => {
    setup.answer(API, () => Response.json(REQUEST, { status: 201 }), "POST");

    const response = await submit({});

    expect(response.status).toBe(201);
    expect(await response.json()).toEqual(REQUEST);
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(setup.requests).toEqual([
      { method: "POST", path: API, search: "", authorization: null, orderAccessToken: TOKEN, idempotencyKey: KEY, clientIp: "203.0.113.7", body: INPUT },
    ]);
  });

  it.each([
    ["no access token", { "order-access-token": "" }, ORDER_ID, 404],
    ["a malformed access token", { "order-access-token": "a b" }, ORDER_ID, 404],
    ["an id that is no UUID", {}, "not-a-uuid", 404],
    ["another origin", { origin: "http://evil.example" }, ORDER_ID, 403],
    ["no key", { "idempotency-key": "" }, ORDER_ID, 400],
  ])("answers %s without asking the API", async (_case, headers, orderId, status) => {
    const response = await submit(headers, orderId);

    expect(response.status).toBe(status);
    if (status === 404) expect(await response.json()).toEqual(NOT_FOUND);
    expect(setup.requests).toEqual([]);
  });

  it("answers 404 with its own text when the API knows no such order for the token", async () => {
    setup.answer(API, () => problem(404, "Zamówienie nie istnieje."), "POST");

    const response = await submit({});

    expect(response.status).toBe(404);
    expect(await response.json()).toEqual(NOT_FOUND);
  });

  it("answers 429 with the detail and Retry-After of the API", async () => {
    setup.answer(API, () => Response.json({ status: 429, detail: "Spróbuj za godzinę." }, { status: 429, headers: { "Retry-After": "60" } }), "POST");

    const response = await submit({});

    expect(response.status).toBe(429);
    expect(await response.json()).toEqual({ detail: "Spróbuj za godzinę." });
    expect(response.headers.get("retry-after")).toBe("60");
  });

  it("answers 503 for a 401 of the API, which never asks a guest for a session", async () => {
    setup.answer(API, () => problem(401), "POST");

    expect((await submit({})).status).toBe(503);
  });
});
