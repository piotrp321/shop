import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { EMPTY_FACETS, makeOffer, makeProduct } from "./fixtures";
import { CatalogUnavailableError } from "./load-catalog";
import { loadListingForRequest } from "./load-listing";

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { "Content-Type": status === 200 ? "application/json" : "application/problem+json" } });
const PAGE = { items: [makeProduct(1)], page: 1, perPage: 24, total: 1, pageCount: 1 };

function stub(handler: (path: string) => Response | Promise<Response>) {
  const fetchMock = vi.fn(async (input: Request | string | URL) => handler(new URL(input instanceof Request ? input.url : String(input)).pathname));
  vi.stubGlobal("fetch", fetchMock);
  return () => fetchMock.mock.calls.map(([input]) => new URL(input instanceof Request ? input.url : String(input)).pathname).sort();
}

beforeEach(() => {
  vi.stubEnv("API_CATALOG_URL", "http://catalog.test");
});
afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
});

describe("loadListingForRequest", () => {
  const ok = (path: string) => (path === "/api/v1/product-offers" ? json({ items: [makeOffer(1)] }) : path === "/api/v1/product-facets" ? json(EMPTY_FACETS) : json(PAGE));

  it("joins the page, its offers and the facets, one request per endpoint", async () => {
    const paths = stub(ok);
    const result = await loadListingForRequest({ brand: ["Puls"] });
    expect(result).toMatchObject({ kind: "ok", products: PAGE, facets: EMPTY_FACETS });
    expect(paths()).toEqual(["/api/v1/product-facets", "/api/v1/product-offers", "/api/v1/products"]);
  });

  it("asks for the facets while the page is still being read (in parallel, not one after the other)", async () => {
    let releasePage: () => void = () => {};
    const gate = new Promise<void>((resolve) => (releasePage = resolve));
    const paths = stub(async (path) => {
      if (path === "/api/v1/products") await gate;
      return ok(path);
    });
    const pending = loadListingForRequest({ category: "parallel" });
    await vi.waitFor(() => expect(paths()).toContain("/api/v1/product-facets"));
    releasePage();
    await pending;
  });

  it("throws when the facets cannot be read, though the page could", async () => {
    vi.spyOn(console, "warn").mockImplementation(() => {});
    stub((path) => (path === "/api/v1/product-facets" ? json({ status: 503 }, 503) : ok(path)));
    await expect(loadListingForRequest({ q: "facets-5xx" })).rejects.toBeInstanceOf(CatalogUnavailableError);
  });

  it("throws when the facets refuse a filter the list accepted", async () => {
    stub((path) => (path === "/api/v1/product-facets" ? json({ status: 400 }, 400) : ok(path)));
    await expect(loadListingForRequest({ q: "facets-400" })).rejects.toBeInstanceOf(CatalogUnavailableError);
  });

  it("returns the answer of the list as it is when the API refuses the filter or does not know the category", async () => {
    stub((path) => (path === "/api/v1/product-facets" ? json({ status: 404 }, 404) : json({ status: 404 }, 404)));
    expect((await loadListingForRequest({ category: "unknown-cat" })).kind).not.toBe("ok");
  });
});
