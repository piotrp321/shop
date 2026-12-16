import { NextRequest } from "next/server";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { getCartDeps } from "@/cart/deps";
import { cartTestDeps } from "@/cart/test-support";
import { GET } from "./route";

vi.mock("@/cart/deps", () => ({ getCartDeps: vi.fn() }));

let setup: ReturnType<typeof cartTestDeps>;

beforeEach(() => {
  setup = cartTestDeps();
  vi.mocked(getCartDeps).mockResolvedValue(setup.deps);
  vi.spyOn(console, "error").mockImplementation(() => {});
});

const API = "/api/v1/pickup-points";
const POINT = { id: "00000000-0000-4000-8000-0000000000e1", code: "WAW-001", name: "Punkt", street: "ul. Prosta 1", postalCode: "00-001", city: "Warszawa", openingHours: "pn–pt 8–20" };
const search = (query: string) => GET(new NextRequest(`http://0.0.0.0:3000/api/pickup-points?query=${encodeURIComponent(query)}&limit=500`));

describe("GET /api/pickup-points", () => {
  it("passes on only the text of the search and answers the points, never cached", async () => {
    setup.answer("GET", API, () => Response.json({ items: [POINT] }));

    const response = await search("Warsz");

    expect(response.status).toBe(200);
    expect(await response.json()).toEqual({ items: [POINT] });
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(setup.calls).toMatchObject([{ method: "GET", path: API, search: "?query=Warsz", authorization: null }]);
  });

  it("passes on the Polish violations of a text the API refuses", async () => {
    const violations = [{ propertyPath: "query", title: "Wpisz co najmniej 2 znaki." }];
    setup.answer("GET", API, () => Response.json({ violations }, { status: 400 }));

    const response = await search("W");

    expect(response.status).toBe(400);
    expect(await response.json()).toEqual({ violations });
  });

  it("answers 503 when the API fails", async () => {
    setup.answer("GET", API, () => new Response(null, { status: 500 }));

    expect((await search("Warsz")).status).toBe(503);
  });
});
