import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

// The page renders client components (filters, sort) that need a router; the tests only read their markup.
vi.mock("next/navigation", async (importOriginal) => ({ ...(await importOriginal<typeof import("next/navigation")>()), useRouter: () => ({ push: vi.fn() }) }));
vi.mock("@/catalog/load-catalog", () => ({ loadCatalogForRequest: vi.fn(), loadUncountedCatalogForRequest: vi.fn(), loadFacetsForRequest: vi.fn() }));
vi.mock("@/catalog/category-tree", () => ({ loadCategoryTreeForRequest: vi.fn() }));

import { loadCategoryTreeForRequest as loadTree } from "@/catalog/category-tree";
import { EMPTY_FACETS, TREE, makeOffer, makeProduct } from "@/catalog/fixtures";
import { loadUncountedCatalogForRequest as loadCatalog, loadFacetsForRequest as loadFacets } from "@/catalog/load-catalog";
import SearchPage, { generateMetadata } from "./page";

type Query = Record<string, string | string[]>;
// `phrase` is the segment as Next.js gives it: encoded.
const props = (phrase: string, page?: string[], query: Query = {}) =>
  ({ params: Promise.resolve({ phrase, page }), searchParams: Promise.resolve(query) }) as unknown as Parameters<typeof SearchPage>[0];
const metaProps = (phrase: string, page?: string[], query: Query = {}) => props(phrase, page, query) as unknown as Parameters<typeof generateMetadata>[0];
const html = async (phrase: string, page?: string[], query: Query = {}) => renderToStaticMarkup(await SearchPage(props(phrase, page, query)));
const digestOf = async (phrase: string, page?: string[], query: Query = {}) =>
  ((await SearchPage(props(phrase, page, query)).catch((error: unknown) => error)) as { digest?: string }).digest;
const NOT_FOUND = "NEXT_HTTP_ERROR_FALLBACK;404";

const okPage = (page = 1, items = [makeProduct(1)]) => ({
  kind: "ok" as const,
  products: { items, page, perPage: 24, total: null, pageCount: null },
  offers: { [makeProduct(1).id]: makeOffer(1) },
});

// The listing reads its page without the count; the total of the same result set comes with the facets.
const givePage = (page: number, total: number, items = total === 0 ? [] : [makeProduct(1)]) => {
  vi.mocked(loadCatalog).mockResolvedValue(okPage(page, items));
  vi.mocked(loadFacets).mockResolvedValue({ ...EMPTY_FACETS, total, reachable: total });
};

beforeEach(() => {
  vi.mocked(loadTree).mockReset().mockResolvedValue(TREE);
  vi.mocked(loadCatalog).mockReset().mockResolvedValue(okPage());
  vi.mocked(loadFacets).mockReset().mockResolvedValue({ ...EMPTY_FACETS, total: 1, reachable: 1 });
  vi.stubEnv("STORE_URL", "http://store.test");
});

afterEach(() => {
  vi.unstubAllEnvs();
});

describe("the search page /szukaj/<phrase>", () => {
  it("searches the phrase of the path and shows the results under „Wyniki dla”, with the count", async () => {
    const markup = await html("kurtki");
    expect(loadCatalog).toHaveBeenCalledExactlyOnceWith({ q: "kurtki" });
    expect(markup).toMatch(/<h1[^>]*>Wyniki dla „kurtki”<\/h1><p[^>]*>1 produkt<\/p>/);
    expect(markup).toContain('aria-label="Ścieżka"');
    expect(markup).toMatch(/<span aria-current="page"[^>]*>Wyniki wyszukiwania<\/span>/);
  });

  it("decodes the phrase: a space, a slash, a question mark, a percent sign and Polish letters", async () => {
    for (const phrase of ["kurtka zimowa", "a/b", "a?b#c", "100%", "a+b", "żółć"]) {
      await html(encodeURIComponent(phrase));
      expect(loadCatalog).toHaveBeenLastCalledWith({ q: phrase });
    }
  });

  it("does not read `q` and `page` of the query: the phrase and the page are in the path", async () => {
    await html("kurtka", undefined, { q: "plecak", page: "5" });
    expect(loadCatalog).toHaveBeenCalledExactlyOnceWith({ q: "kurtka" });
  });

  it("has no structured data (the Organization and the WebSite belong to the home page only)", async () => {
    expect(await html("kurtki")).not.toContain("ld+json");
  });

  it("answers 404 for a phrase that cannot be decoded and for more segments than a page number", async () => {
    expect(await digestOf("%E0%A4%A")).toBe(NOT_FOUND);
    expect(await digestOf("kurtka", ["2", "3"])).toBe(NOT_FOUND);
    expect(await digestOf("kurtka", ["x"])).toBe(NOT_FOUND);
    expect(await digestOf("kurtka", ["02"])).toBe(NOT_FOUND);
    expect(loadCatalog).not.toHaveBeenCalled();
  });

  it("redirects permanently (308) to the normalised phrase, keeping the page and the query", async () => {
    expect(await digestOf(encodeURIComponent("  kurtka  "), ["2"], { sort: "nazwa" })).toBe("NEXT_REDIRECT;replace;/szukaj/kurtka/2?sort=nazwa;308;");
    expect(await digestOf(encodeURIComponent("a".repeat(120)))).toBe(`NEXT_REDIRECT;replace;/szukaj/${"a".repeat(100)};308;`);
    expect(loadCatalog).not.toHaveBeenCalled();
  });

  it("redirects /szukaj/<phrase>/1 permanently (308) to the address without the number, keeping the query", async () => {
    expect(await digestOf("kurtka", ["1"], { o: "Kolor:czarne" })).toBe("NEXT_REDIRECT;replace;/szukaj/kurtka?o=Kolor%3Aczarne;308;");
    expect(loadCatalog).not.toHaveBeenCalled();
  });

  it("answers 404 for a page past the last one, in the page and in the metadata", async () => {
    givePage(5, 60);
    expect(await digestOf("kurtka", ["5"])).toBe(NOT_FOUND);
    expect(await generateMetadata(metaProps("kurtka", ["5"]))).toEqual({});
  });

  it("keeps an empty first page (200) and shows a later page", async () => {
    givePage(1, 0);
    expect(await digestOf("xyz")).toBeUndefined();
    givePage(2, 60);
    expect(await digestOf("kurtka", ["2"])).toBeUndefined();
    expect(loadCatalog).toHaveBeenLastCalledWith({ q: "kurtka", page: "2" });
  });

  describe("a phrase of fewer than 2 characters", () => {
    it.each(["k", "ą"])("says to type 2 characters, without asking for products: %j", async (phrase) => {
      const markup = await html(encodeURIComponent(phrase));
      expect(markup).toContain("Wpisz co najmniej 2 znaki.");
      expect(loadCatalog).not.toHaveBeenCalled();
    });

    it("answers 404 for a later page of it", async () => {
      expect(await digestOf("k", ["2"])).toBe(NOT_FOUND);
    });

    it("redirects a phrase of white space to the address of the normalised one (empty: /szukaj)", async () => {
      expect(await digestOf("%20k%20")).toBe("NEXT_REDIRECT;replace;/szukaj/k;308;");
      expect(await digestOf("%20")).toBe("NEXT_REDIRECT;replace;/szukaj;308;");
    });

    it("has the title Wyszukiwanie, is noindex, follow and has no canonical address", async () => {
      const metadata = await generateMetadata(metaProps("k"));
      expect(metadata).toMatchObject({ title: "Wyszukiwanie | Worf", robots: { index: false, follow: true } });
      expect(metadata).not.toHaveProperty("alternates");
      expect(loadCatalog).not.toHaveBeenCalled();
    });
  });

  it("maps the sort and the filters of the query and the page of the path like a listing does", async () => {
    givePage(2, 60);
    await html("kurtka", ["2"], { sort: "trafnosc", "cena-od": "100", "cena-do": "250", dostepne: "1", o: ["Kolor:czarne", "Rozmiar:42"] });
    expect(loadCatalog).toHaveBeenCalledExactlyOnceWith({
      q: "kurtka",
      option: ["Kolor:czarne", "Rozmiar:42"],
      priceMin: "10000",
      priceMax: "25000",
      available: true,
      sort: "relevance",
      page: "2",
    });
  });

  it("narrows the search to the category of `kategoria`, by its slug path, with the path in the breadcrumbs and a removable filter", async () => {
    const markup = await html("kurtka", undefined, { kategoria: "bieganie/buty" });
    expect(loadCatalog).toHaveBeenCalledExactlyOnceWith({ category: "buty", q: "kurtka" });
    expect(markup).toContain('href="/szukaj/kurtka">Wyniki wyszukiwania</a>');
    expect(markup).toContain('href="/szukaj/kurtka?kategoria=bieganie">Bieganie</a>');
    expect(markup).toMatch(/<span aria-current="page"[^>]*>Buty<\/span>/);
    expect(markup).toContain("Usuń filtr: Kategoria: Buty");
    expect(markup).toContain('<input type="hidden" name="kategoria" value="bieganie/buty"/>');
  });

  it("shows the invalid filter message, without asking for products, for an unknown `kategoria`", async () => {
    for (const kategoria of ["nie-ma", "buty", "bieganie/kaski", "bieganie//buty", "bieganie/buty/trailowe/dalej"]) {
      expect(await html("kurtka", undefined, { kategoria })).toContain("Nieprawidłowy filtr");
    }
    expect(loadCatalog).not.toHaveBeenCalled();
  });

  it("shows the invalid filter message when the API rejects a value, and the page is noindex", async () => {
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "invalid-filter" });
    expect(await html("kurtka", undefined, { "cena-od": "abc" })).toContain("Nieprawidłowy filtr");
    expect(loadCatalog).toHaveBeenCalledExactlyOnceWith({ q: "kurtka", priceMin: "abc" });
    const metadata = await generateMetadata(metaProps("kurtka", undefined, { "cena-od": "abc" }));
    expect(metadata).toMatchObject({ title: "Nieprawidłowy filtr | Worf", robots: { index: false } });
    expect(metadata).not.toHaveProperty("alternates");
  });

  it("links from the invalid filter message back to the search for the phrase, without filters and sort", async () => {
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "invalid-filter" });
    const markup = await html("kurtka%20zimowa", undefined, { "cena-od": "99,50", sort: "popularne", kategoria: "nie-ma" });
    expect(markup).toContain('href="/szukaj/kurtka%20zimowa">Pokaż wyniki bez filtrów</a>');
  });

  it("treats a category the API no longer knows as an invalid filter", async () => {
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "unknown-category" });
    expect(await html("kurtka", undefined, { kategoria: "bieganie" })).toContain("Nieprawidłowy filtr");
  });

  it("fails (the error page) when the category tree cannot be read, with or without `kategoria`, so Varnish keeps no page without the menu", async () => {
    vi.mocked(loadTree).mockRejectedValue(new Error("GET /api/v1/categories failed with status 503."));
    await expect(html("kurtka", undefined, { kategoria: "bieganie" })).rejects.toThrow(/503/);
    await expect(html("kurtka")).rejects.toThrow(/503/);
    await expect(html("k")).rejects.toThrow(/503/);
  });

  it("says nothing was found and links to all the products", async () => {
    givePage(1, 0);
    const markup = await html("xyz");
    expect(markup).toContain("Nie znaleźliśmy produktów.");
    expect(markup).toContain('href="/">Zobacz wszystkie produkty</a>');
  });

  it("paginates in the path of the search, keeping the filters in the query", async () => {
    givePage(2, 60);
    const markup = await html("kurtka", ["2"], { o: "Kolor:czarne" });
    expect(markup).toContain('href="/szukaj/kurtka/3?o=Kolor%3Aczarne"');
    expect(markup).toContain('href="/szukaj/kurtka?o=Kolor%3Aczarne"');
  });

  it("writes the phrase encoded in the addresses of the page", async () => {
    givePage(1, 60);
    const markup = await html(encodeURIComponent("a/b c"));
    expect(markup).toContain('href="/szukaj/a%2Fb%20c/2"');
  });

  describe("generateMetadata", () => {
    it("needs no STORE_URL: the page has no address of its own to publish", async () => {
      vi.stubEnv("STORE_URL", "");
      await expect(generateMetadata(metaProps("kurtki"))).resolves.toMatchObject({ title: "Wyniki dla „kurtki” | Worf" });
    });

    it("leaves a redirect and a 404 to the page", async () => {
      expect(await generateMetadata(metaProps("%20kurtka"))).toEqual({});
      expect(await generateMetadata(metaProps("%E0%A4%A"))).toEqual({});
    });
  });
});

describe("the search page when the products cannot be loaded now", () => {
  it("rejects, so the page is a 5xx that Varnish does not keep", async () => {
    vi.mocked(loadCatalog).mockRejectedValue(new Error("catalog unavailable"));
    await expect(html("buty", undefined, { kategoria: "bieganie" })).rejects.toThrow("catalog unavailable");
  });
});
