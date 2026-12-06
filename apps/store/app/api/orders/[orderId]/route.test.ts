import { NextRequest } from "next/server";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { getAuthDeps } from "@/auth/deps";
import { accountTestDeps, detail, ORDER_ID, problem, quiet } from "@/account/test-support";
import { GET } from "./route";

vi.mock("@/auth/deps", () => ({ getAuthDeps: vi.fn() }));

let setup: ReturnType<typeof accountTestDeps>;

beforeEach(() => {
  setup = accountTestDeps();
  vi.mocked(getAuthDeps).mockResolvedValue(setup.deps);
  quiet();
});

const PATH = `/api/v1/orders/${ORDER_ID}`;
const TOKEN = "dGhpcy1pcy1hLXRva2VuLW9mLXRoZS1ndWVzdC0xMjM";
const NOT_FOUND = { detail: "Nie znaleźliśmy zamówienia." };
const read = (orderId: string, accessToken?: string) =>
  GET(new NextRequest(`http://0.0.0.0:3000/api/orders/${orderId}`, { headers: accessToken === undefined ? {} : { "Order-Access-Token": accessToken } }), {
    params: Promise.resolve({ orderId }),
  });

describe("GET /api/orders/[orderId]", () => {
  it("answers the order of the API as it is, asked with the access token and without a token of a session, and is never cached", async () => {
    setup.answer(PATH, () => Response.json(detail()));

    const response = await read(ORDER_ID, TOKEN);

    expect(response.status).toBe(200);
    expect(await response.json()).toEqual(detail());
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(setup.requests).toEqual([{ method: "GET", path: PATH, search: "", authorization: null, orderAccessToken: TOKEN }]);
  });

  it.each([
    ["no access token", ORDER_ID, undefined],
    ["an empty access token", ORDER_ID, ""],
    ["an access token that no order can have", ORDER_ID, "a b"],
    ["an access token longer than any", ORDER_ID, "a".repeat(129)],
    ["an id that is no UUID", "not-a-uuid", TOKEN],
  ])("answers 404 for %s and does not ask the API", async (_case, orderId, token) => {
    const response = await read(orderId, token);

    expect(response.status).toBe(404);
    expect(await response.json()).toEqual(NOT_FOUND);
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(setup.requests).toEqual([]);
  });

  it("answers 404 with its own text when the API knows no such order for the token", async () => {
    setup.answer(PATH, () => problem(404, "Zamówienie nie istnieje."));

    const response = await read(ORDER_ID, TOKEN);

    expect(response.status).toBe(404);
    expect(await response.json()).toEqual(NOT_FOUND);
  });

  it.each([
    ["a 401 (no token of a session is sent, so a bug)", () => problem(401)],
    ["a 500", () => problem(500)],
    ["a 200 without an order", () => Response.json({ orderId: ORDER_ID })],
  ])("answers 503 for %s of the API", async (_case, respond) => {
    setup.answer(PATH, respond);

    const response = await read(ORDER_ID, TOKEN);

    expect(response.status).toBe(503);
    expect(response.headers.get("cache-control")).toBe("private, no-store");
  });

  it("answers 503 when the API cannot be reached", async () => {
    setup.answer(PATH, () => {
      throw new TypeError("fetch failed");
    });

    const response = await read(ORDER_ID, TOKEN);

    expect(response.status).toBe(503);
  });

  it("answers 503 with no-store without its dependencies", async () => {
    vi.mocked(getAuthDeps).mockRejectedValue(new Error("Missing environment variables: STORE_URL."));

    const response = await read(ORDER_ID, TOKEN);

    expect(response.status).toBe(503);
    expect(response.headers.get("cache-control")).toBe("private, no-store");
  });
});
