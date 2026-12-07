import { NextRequest } from "next/server";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { getAuthDeps } from "@/auth/deps";
import { sessionData, signedSessionCookie } from "@/auth/test-support";
import { accountTestDeps, ORDER_ID, problem, quiet } from "@/account/test-support";
import { GET } from "./route";

vi.mock("@/auth/deps", () => ({ getAuthDeps: vi.fn() }));

let setup: ReturnType<typeof accountTestDeps>;

beforeEach(() => {
  setup = accountTestDeps();
  vi.mocked(getAuthDeps).mockResolvedValue(setup.deps);
  quiet();
});

const PATH = `/api/v1/me/orders/${ORDER_ID}/invoices`;
const list = (orderId: string, cookie?: string) =>
  GET(new NextRequest(`http://0.0.0.0:3000/api/account/orders/${orderId}/invoices`, { headers: cookie ? { cookie } : {} }), {
    params: Promise.resolve({ orderId }),
  });

const signedIn = async (accessToken = "access-9") => {
  const id = await setup.deps.sessions.create(sessionData({ accessToken }));
  return { id, cookie: signedSessionCookie(id) };
};

const invoice = {
  invoiceId: "0199a0b0-0000-7000-8000-0000000000bb",
  kind: "invoice",
  number: "FV/2026/12/000001",
  issuedAt: "2026-12-02T09:00:00+00:00",
  totalGross: 12300,
  currency: "PLN",
  correctedInvoiceId: null,
};

describe("GET /api/account/orders/[orderId]/invoices", () => {
  it("answers the documents of the API as they are, called with the token of the session, and is never cached", async () => {
    const { cookie } = await signedIn("access-9");
    setup.answer(PATH, () => Response.json([invoice]));

    const response = await list(ORDER_ID, cookie);

    expect(response.status).toBe(200);
    expect(await response.json()).toEqual([invoice]);
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(setup.requests).toEqual([{ method: "GET", path: PATH, search: "", authorization: "Bearer access-9" }]);
  });

  it("answers an empty list for an id that is no UUID without asking the API", async () => {
    const { cookie } = await signedIn();

    const response = await list("..%2Fme", cookie);

    expect(response.status).toBe(200);
    expect(await response.json()).toEqual([]);
    expect(setup.requests).toEqual([]);
  });

  it("answers 401 without the cookie and does not ask the API", async () => {
    expect((await list(ORDER_ID)).status).toBe(401);
    expect(setup.requests).toEqual([]);
  });

  it.each([
    ["503", () => problem(503)],
    ["a body that is no list", () => Response.json({ items: [] })],
  ])("answers the generic 503 for %s and keeps the session", async (_name, respond) => {
    const { id, cookie } = await signedIn();
    setup.answer(PATH, respond);

    const response = await list(ORDER_ID, cookie);

    expect(response.status).toBe(503);
    expect(await setup.deps.sessions.get(id)).not.toBeNull();
  });
});
