import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { EMPTY_FACETS, makeOffer, makeProduct } from "./fixtures";
import { CatalogUnavailableError } from "./load-catalog";
import { loadListingForRequest } from "./load-listing";

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { "Content-Type": status === 200 ? "application/json" : "application/problem+json" } });
const PAGE = { items: [makeProduct(1)], page: 1, perPage: 24, total: null, pageCount: null };
const FACETS = { ...EMPTY_FACETS, total: 50, reachable: 50 };

const urlOf = (input: Request | string | URL) => new URL(input instanceof Request ? input.url : String(input));

function stub(handler: (path: string) => Response | Promise<Response>) {
  const fetchMock = vi.fn(async (input: Request | string | URL) => handler(urlOf(input).pathname));
  vi.stubGlobal("fetch", fetchMock);
  const paths = () => fetchMock.mock.calls.map(([input]) => urlOf(input).pathname).sort();
  paths.urls = () => fetchMock.mock.calls.map(([input]) => urlOf(input));
  return paths;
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
  const ok = (path: string) => (path === "/api/v1/product-offers" ? json({ items: [makeOffer(1)] }) : path === "/api/v1/product-facets" ? json(FACETS) : json(PAGE));

  it("joins the page, its offers and the facets, one request per endpoint", async () => {
    const paths = stub(ok);
    const result = await loadListingForRequest({ brand: ["Puls"] });
    expect(result).toMatchObject({ kind: "ok", products: { ...PAGE, total: 50, pageCount: 3 }, facets: FACETS });
    expect(paths()).toEqual(["/api/v1/product-facets", "/api/v1/product-offers", "/api/v1/products"]);
  });

  it("reads the list without the count and takes the total and the pages from the facets", async () => {
    const requests = stub(ok);
    await loadListingForRequest({ category: "counted" });
    const urls = requests.urls();
    expect(urls.find((url) => url.pathname === "/api/v1/products")?.searchParams.get("count")).toBe("false");
    expect(urls.find((url) => url.pathname === "/api/v1/product-facets")?.searchParams.has("count")).toBe(false);
  });

  it.each([
    [{ total: 0, reachable: 0 }, 0],
    [{ total: 24, reachable: 24 }, 1],
    [{ total: 25, reachable: 25 }, 2],
    // Past the window of the search the total stays exact, the pages are those that can be read.
    [{ total: 10_000_000, reachable: 10_000 }, 417],
  ])("counts the pages of the reachable results of %j: %i", async (counts, pageCount) => {
    stub((path) => (path === "/api/v1/product-facets" ? json({ ...EMPTY_FACETS, ...counts }) : ok(path)));
    const result = await loadListingForRequest({ q: `pages-${pageCount}` });
    expect(result).toMatchObject({ kind: "ok", products: { total: counts.total, pageCount } });
  });

  it("keeps an empty page of a listing that has results (a page past the end)", async () => {
    stub((path) => (path === "/api/v1/products" ? json({ ...PAGE, items: [], page: 9 }) : path === "/api/v1/product-facets" ? json(FACETS) : ok(path)));
    const result = await loadListingForRequest({ q: "past-end", page: "9" });
    expect(result).toMatchObject({ kind: "ok", products: { items: [], page: 9, total: 50, pageCount: 3 } });
  });

  it("throws when the list answers with totals, which a page read without the count does not have", async () => {
    vi.spyOn(console, "warn").mockImplementation(() => {});
    stub((path) => (path === "/api/v1/products" ? json({ ...PAGE, total: 1, pageCount: 1 }) : ok(path)));
    await expect(loadListingForRequest({ q: "counted-page" })).rejects.toBeInstanceOf(CatalogUnavailableError);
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
