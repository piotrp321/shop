import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

// The pages render client components (filters, sort) that need a router; the test only reads their markup.
vi.mock("next/navigation", async (importOriginal) => ({ ...(await importOriginal<typeof import("next/navigation")>()), useRouter: () => ({ push: vi.fn() }) }));

import { EMPTY_FACETS, TREE, makeOffer, makeProduct } from "@/catalog/fixtures";
import { LISTING_CACHE_PREFIX, LISTING_HTML_REVALIDATE_SECONDS, listingCachePath } from "@/catalog/listing-cache";
import CategoryPage, { generateMetadata as categoryMetadata } from "../c/[...path]/page";
import Home, { generateMetadata as homeMetadata } from "../page";
import SearchPage, { generateMetadata as searchMetadata } from "../szukaj/page";
import SearchSlot from "../@search/szukaj/page";
import * as cachedCategory from "./[query]/c/[...path]/page";
import * as cachedHome from "./[query]/page";
import * as cachedSearch from "./[query]/szukaj/page";
import * as cachedSearchSlot from "../@search/listing-cache/[query]/szukaj/page";

const json = (body: unknown) => new Response(JSON.stringify(body), { headers: { "Content-Type": "application/json" } });
const PAGE = { items: [makeProduct(1)], page: 2, perPage: 24, total: 40, pageCount: 2, facets: EMPTY_FACETS };

let requested: string[];

beforeEach(() => {
  requested = [];
  vi.stubEnv("API_CATALOG_URL", "http://catalog.test");
  vi.stubEnv("STORE_URL", "http://store.test");
  vi.stubGlobal(
    "fetch",
    vi.fn(async (input: Request | string | URL) => {
      const url = new URL(input instanceof Request ? input.url : String(input));
      requested.push(url.pathname + url.search);
      if (url.pathname === "/api/v1/categories") return json(TREE);
      if (url.pathname === "/api/v1/product-offers") return json({ items: [makeOffer(1, { fromGross: 5490 })] });
      return json(PAGE);
    }),
  );
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
});

/** The `[query]` segment (and the category path) the proxy rewrites the address to. */
function internalParams(pathname: string, search: string) {
  const [query, , ...path] = listingCachePath(pathname, new URLSearchParams(search))!.slice(LISTING_CACHE_PREFIX.length + 1).split("/");
  return { query: query!, path };
}

type AnyProps = never;
const publicProps = (search: string, path?: string[]) =>
  ({ params: Promise.resolve(path ? { path } : {}), searchParams: Promise.resolve(Object.fromEntries([...new URLSearchParams(search).keys()].map((key) => {
    const values = new URLSearchParams(search).getAll(key);
    return [key, values.length > 1 ? values : values[0]];
  }))) }) as AnyProps;
const cachedProps = (pathname: string, search: string) => {
  const { query, path } = internalParams(pathname, search);
  return { params: Promise.resolve(path.length > 0 ? { query, path } : { query }), searchParams: Promise.resolve({}) } as AnyProps;
};

/** The markup, the metadata and the API reads of one render. */
async function render(page: (props: AnyProps) => Promise<unknown>, metadata: (props: AnyProps) => Promise<unknown>, props: AnyProps) {
  requested = [];
  const markup = renderToStaticMarkup((await page(props)) as React.ReactElement);
  const meta = await metadata(props);
  return { markup, meta, requested: [...requested].sort() };
}

const FILTERS = "o=Kolor%3Aczarne&o=Rozmiar%3A42&cena-od=100&cena-do=200&dostepne=1&sort=cena-rosnaco&page=2";

describe("a listing rendered for the HTML cache", () => {
  it("is the home page of the same parameters: markup, metadata and the reads of the API", async () => {
    for (const search of ["", FILTERS]) {
      expect(await render(cachedHome.default, cachedHome.generateMetadata, cachedProps("/", search))).toEqual(await render(Home, homeMetadata, publicProps(search)));
    }
  });

  it("is the category page of the same path and parameters", async () => {
    for (const search of ["", FILTERS]) {
      expect(await render(cachedCategory.default, cachedCategory.generateMetadata, cachedProps("/c/bieganie/buty", search))).toEqual(
        await render(CategoryPage, categoryMetadata, publicProps(search, ["bieganie", "buty"])),
      );
    }
  });

  it("is the search page of the same parameters, with the phrase in the search box of the header", async () => {
    for (const search of ["q=%C5%BC%C3%B3%C5%82te+kurtki", `q=kurtki&kategoria=bieganie%2Fbuty&${FILTERS}`]) {
      expect(await render(cachedSearch.default, cachedSearch.generateMetadata, cachedProps("/szukaj", search))).toEqual(await render(SearchPage, searchMetadata, publicProps(search)));
      expect(renderToStaticMarkup(await cachedSearchSlot.default(cachedProps("/szukaj", search)))).toBe(renderToStaticMarkup(await SearchSlot(publicProps(search))));
    }
  });

  // `force-static` makes cookies() and headers() empty, so no entry shared by every visitor holds anything of one of them;
  // the revalidation bounds the age of the HTML (W16).
  it("is static, the same for every visitor, and kept for the lifetime of a listing", () => {
    for (const route of [cachedHome, cachedCategory, cachedSearch]) {
      expect(route.dynamic).toBe("force-static");
      expect(route.revalidate).toBe(LISTING_HTML_REVALIDATE_SECONDS);
    }
  });
});
