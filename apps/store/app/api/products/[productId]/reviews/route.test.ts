import { NextRequest } from "next/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { makeRatedReviews } from "@/catalog/fixtures";
import { GET } from "./route";

const PRODUCT = "00000000-0000-4000-8000-000000000001";
const PAGE = { ...makeRatedReviews(), nextPage: 3 };

let requested: URL[];

function stubApi(respond: () => Response) {
  requested = [];
  vi.stubGlobal(
    "fetch",
    vi.fn(async (input: Request | string | URL) => {
      requested.push(new URL(input instanceof Request ? input.url : String(input)));
      return respond();
    }),
  );
}

beforeEach(() => {
  vi.stubEnv("API_CATALOG_URL", "http://catalog.test");
  vi.spyOn(console, "error").mockImplementation(() => {});
});

afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
});

const read = (search: string, productId = PRODUCT) =>
  GET(new NextRequest(`http://0.0.0.0:3000/api/products/${productId}/reviews${search}`), { params: Promise.resolve({ productId }) });

describe("GET /api/products/[productId]/reviews", () => {
  it("answers the page of the API, read through Varnish with the page number only, never cached", async () => {
    stubApi(() => Response.json(PAGE));

    const response = await read("?page=2&sort=x");

    expect(response.status).toBe(200);
    expect(await response.json()).toEqual(PAGE);
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(requested.map((url) => url.href)).toEqual([`http://catalog.test/api/v1/products/${PRODUCT}/reviews?page=2`]);
  });

  it.each(["", "?page=0", "?page=x", "?page=1000", "?page=2.5"])("answers 400 for the query %j and does not ask the API", async (search) => {
    stubApi(() => Response.json(PAGE));

    expect((await read(search)).status).toBe(400);
    expect(requested).toEqual([]);
  });

  it("answers 400 for a page the API refuses", async () => {
    stubApi(() => Response.json({ status: 400 }, { status: 400 }));

    expect((await read("?page=101")).status).toBe(400);
  });

  it("answers 404 for an id that is no UUID and does not ask the API", async () => {
    stubApi(() => Response.json(PAGE));

    expect((await read("?page=2", "p1")).status).toBe(404);
    expect(requested).toEqual([]);
  });

  it.each([
    ["a 500", () => Response.json({ status: 500 }, { status: 500 })],
    ["a body that is no page", () => Response.json({ items: null })],
    [
      "no answer",
      () => {
        throw new TypeError("fetch failed");
      },
    ],
  ])("answers the generic 503 for %s", async (_name, respond) => {
    stubApi(respond);

    const response = await read("?page=2");

    expect(response.status).toBe(503);
    expect(response.headers.get("cache-control")).toBe("private, no-store");
  });
});
