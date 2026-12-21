import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

// React's `cache` memoises only inside a server render, and this test runs outside one. This stand-in memoises by
// arguments until `newRequest()` is called, which is what the real `cache` does within one request; the test then
// proves that `generateMetadata` and the page ask the cached loader for the same arguments.
const memo = vi.hoisted(() => {
  const results = new Map<unknown, Map<string, unknown>>();
  return {
    newRequest: () => results.clear(),
    cache: <A extends unknown[], R>(fn: (...args: A) => R) =>
      (...args: A): R => {
        const perFn = results.get(fn) ?? new Map<string, unknown>();
        results.set(fn, perFn);
        const key = JSON.stringify(args);
        if (!perFn.has(key)) perFn.set(key, fn(...args));
        return perFn.get(key) as R;
      },
  };
});
vi.mock("react", async (importOriginal) => ({ ...(await importOriginal<typeof import("react")>()), cache: memo.cache }));

// The page renders client components (filters, sort) that need a router; the test only reads their markup.
vi.mock("next/navigation", async (importOriginal) => ({ ...(await importOriginal<typeof import("next/navigation")>()), useRouter: () => ({ push: vi.fn() }) }));

import { loadMenuCategories } from "@/catalog/category-tree";
import { makeBanner } from "@/content/fixtures";
import { EMPTY_FACETS, TREE, makeDetails, makeOffer, makeProduct, makeReviews } from "@/catalog/fixtures";
import CatalogPage, { generateMetadata as catalogMetadata } from "./[...path]/page";
import RootLayout from "./layout";
import Home, { generateMetadata } from "./page";
import SearchPage, { generateMetadata as searchMetadata } from "./szukaj/[phrase]/[[...page]]/page";

const json = (body: unknown) => new Response(JSON.stringify(body), { headers: { "Content-Type": "application/json" } });
const PAGE = { items: [makeProduct(1)], page: 2, perPage: 24, total: 40, pageCount: 2 };

let requested: string[];

beforeEach(() => {
  memo.newRequest();
  requested = [];
  vi.stubEnv("API_CATALOG_URL", "http://catalog.test");
  vi.stubEnv("STORE_URL", "http://store.test");
  vi.stubGlobal(
    "fetch",
    vi.fn(async (input: Request | string | URL) => {
      const url = new URL(input instanceof Request ? input.url : String(input));
      requested.push(url.pathname);
      if (url.pathname === "/api/v1/categories") return json(TREE);
      if (url.pathname === "/api/v1/content/home") return json({ banners: [makeBanner(1)], sections: [], featuredCategoryIds: ["bieganie"] });
      if (url.pathname.startsWith("/api/v1/product-views/")) return json({ details: makeDetails(1), offer: makeOffer(1, { fromGross: 5490 }), reviews: makeReviews() });
      if (url.pathname.endsWith("/similar")) return json({ items: [makeProduct(2)] });
      if (url.pathname === "/api/v1/product-facets") return json({ ...EMPTY_FACETS, total: 40, reachable: 40 });
      if (url.pathname.startsWith("/api/v1/products/")) return json(makeDetails(1));
      if (url.pathname === "/api/v1/product-offers") return json({ items: [makeOffer(1, { fromGross: 5490 }), makeOffer(2, { fromGross: 5490 })] });
      return json(url.searchParams.get("count") === "false" ? { ...PAGE, total: null, pageCount: null } : PAGE);
    }),
  );
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
});

const props = (query: Record<string, string | string[]>) =>
  ({ searchParams: Promise.resolve(query) }) as unknown as Parameters<typeof Home>[0];
const catalogProps = (path: string[], query: Record<string, string | string[]> = {}) =>
  ({ params: Promise.resolve({ path }), searchParams: Promise.resolve(query) }) as unknown as Parameters<typeof CatalogPage>[0];
const searchProps = (phrase: string, page?: string[], query: Record<string, string | string[]> = {}) =>
  ({ params: Promise.resolve({ phrase, page }), searchParams: Promise.resolve(query) }) as unknown as Parameters<typeof SearchPage>[0];

// The list, its facets and the offers of the page, and the tree of the header.
const THREE = ["/api/v1/categories", "/api/v1/product-facets", "/api/v1/product-offers", "/api/v1/products"];

// The root layout reads the tree through `loadMenuCategories`, in parallel with the page.
describe("catalogue page requests", () => {
  it("makes one request per endpoint for the home page, which shows the hero and the tiles from the content and the tree the layout reads", async () => {
    const request = props({});
    const [, , page] = await Promise.all([loadMenuCategories(), generateMetadata(request), Home(request)]);
    expect(requested.sort()).toEqual(["/api/v1/categories", "/api/v1/content/home", "/api/v1/product-facets", "/api/v1/product-offers", "/api/v1/products"]);
    const markup = renderToStaticMarkup(page);
    expect(markup).toContain("Baner 1");
    expect(markup).toContain('href="/bieganie"');
  });

  it("makes one request per endpoint for a later page of all the products (/2)", async () => {
    const request = catalogProps(["2"]);
    await Promise.all([loadMenuCategories(), catalogMetadata(request as never), CatalogPage(request)]);
    expect(requested.sort()).toEqual(THREE);
  });

  it("makes one request per endpoint for filters on the home page", async () => {
    const request = props({ "cena-od": "100", o: ["Kolor:czarne", "Rozmiar:42"] });
    await Promise.all([loadMenuCategories(), generateMetadata(request), Home(request)]);
    expect(requested.sort()).toEqual(THREE);
  });

  it("makes one request per endpoint for a category page, also a later one", async () => {
    const request = catalogProps(["bieganie", "buty", "2"]);
    await Promise.all([loadMenuCategories(), catalogMetadata(request as never), CatalogPage(request)]);
    expect(requested.sort()).toEqual(THREE);
  });

  it("makes one product page, one similar products and one categories request for a product page", async () => {
    const request = catalogProps(["p1-produkt-1"]);
    await Promise.all([loadMenuCategories(), catalogMetadata(request as never), CatalogPage(request)]);
    // The details, the offer and the reviews of the product are one read; the shelf reads the offers of the similar products.
    expect(requested.sort()).toEqual([
      "/api/v1/categories",
      "/api/v1/product-offers",
      "/api/v1/product-views/1",
      `/api/v1/products/${makeDetails(1).id}/similar`,
    ]);
  });

  it("makes one request per endpoint for the search page, with filters, also a later one", async () => {
    const request = searchProps("kurtki", ["2"], { sort: "cena-rosnaco", o: "Kolor:czarne" });
    await Promise.all([loadMenuCategories(), searchMetadata(request as never), SearchPage(request as never)]);
    expect(requested.sort()).toEqual(THREE);
  });

  it("makes one request per endpoint for a search narrowed to a category", async () => {
    const request = searchProps("kurtki", undefined, { kategoria: "bieganie/buty" });
    await Promise.all([loadMenuCategories(), searchMetadata(request as never), SearchPage(request as never)]);
    expect(requested.sort()).toEqual(THREE);
  });

  it("makes no products request for a phrase that is too short", async () => {
    const request = searchProps("k");
    await Promise.all([loadMenuCategories(), searchMetadata(request as never), SearchPage(request as never)]);
    expect(requested).toEqual(["/api/v1/categories"]);
  });

  it("makes no categories request of its own for the footer: layout (header and footer) and page share one", async () => {
    const request = props({});
    const [layout] = await Promise.all([
      RootLayout({ children: null } as unknown as Parameters<typeof RootLayout>[0]),
      generateMetadata(request),
      Home(request),
    ]);
    expect(renderToStaticMarkup(layout)).toMatch(/<footer[\s\S]*href="\/bieganie"[\s\S]*<\/footer>/);
    expect(requested.filter((path) => path === "/api/v1/categories")).toHaveLength(1);
  });

  it("asks again on the next request", async () => {
    await generateMetadata(props({}));
    memo.newRequest();
    await generateMetadata(props({}));
    expect(requested).toHaveLength(6); // the list, its facets and its offers, twice
  });
});
