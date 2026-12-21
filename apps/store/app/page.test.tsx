import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

// The page renders client components (filters, sort) that need a router; the tests only read their markup.
vi.mock("next/navigation", async (importOriginal) => ({ ...(await importOriginal<typeof import("next/navigation")>()), useRouter: () => ({ push: vi.fn() }) }));
vi.mock("@/catalog/load-catalog", () => ({ loadCatalogForRequest: vi.fn(), loadUncountedCatalogForRequest: vi.fn(), loadFacetsForRequest: vi.fn() }));
vi.mock("@/catalog/category-tree", () => ({ loadCategoryTreeForRequest: vi.fn() }));
vi.mock("@/content/load-content", () => ({ loadHomeContentForRequest: vi.fn() }));

import { loadCategoryTreeForRequest as loadTree } from "@/catalog/category-tree";
import { EMPTY_FACETS, TREE, makeOffer, makeProduct } from "@/catalog/fixtures";
import { loadCatalogForRequest as loadSection, loadUncountedCatalogForRequest as loadCatalog, loadFacetsForRequest as loadFacets } from "@/catalog/load-catalog";
import { makeBanner, makeSection } from "@/content/fixtures";
import { loadHomeContentForRequest as loadContent } from "@/content/load-content";
import Home, { generateMetadata } from "./page";

type Query = Record<string, string | string[]>;
const props = (query: Query = {}) => ({ searchParams: Promise.resolve(query) }) as unknown as Parameters<typeof Home>[0];
const metaProps = (query: Query = {}) => props(query) as unknown as Parameters<typeof generateMetadata>[0];

const okPage = (page = 1, items = [makeProduct(1)]) => ({
  kind: "ok" as const,
  products: { items, page, perPage: 24, total: null, pageCount: null },
  offers: { [makeProduct(1).id]: makeOffer(1) },
});
const countedPage = (items = [makeProduct(1)]) => ({
  ...okPage(1, items),
  products: { items, page: 1, perPage: 24, total: items.length, pageCount: 1 },
});
const facetsOf = (total: number) => ({ ...EMPTY_FACETS, total, reachable: total });

beforeEach(() => {
  vi.mocked(loadTree).mockReset().mockResolvedValue(TREE);
  vi.mocked(loadCatalog).mockReset().mockResolvedValue(okPage());
  vi.mocked(loadSection).mockReset().mockResolvedValue(countedPage());
  vi.mocked(loadFacets).mockReset().mockResolvedValue(facetsOf(1));
  vi.mocked(loadContent).mockReset().mockResolvedValue({ banners: [makeBanner(1)], sections: [], featuredCategoryIds: ["bieganie", "rower"] });
  vi.stubEnv("STORE_URL", "http://store.test");
});

afterEach(() => {
  vi.unstubAllEnvs();
});

describe("Home page", () => {
  it("lists all the products with the count, without breadcrumbs, reading the tree once for the header", async () => {
    const markup = renderToStaticMarkup(await Home(props({ sort: ["cena-rosnaco", "nazwa"] })));
    expect(markup).toMatch(/<h1[^>]*>Wszystkie produkty<\/h1><p[^>]*>1 produkt<\/p>/);
    expect(markup).not.toContain('aria-label="Ścieżka"');
    expect(loadCatalog).toHaveBeenCalledWith({ sort: "price_asc" });
    expect(loadTree).toHaveBeenCalledOnce();
  });

  describe("filters and sorting", () => {
    const FILTERED: Query = {
      sort: "cena-rosnaco",
      "cena-od": "100",
      "cena-do": "250",
      dostepne: "1",
      o: ["Kolor:czarne", "Rozmiar:42"],
    };

    it("asks the API for the sort, the filters (whole zloty as grosze) and the options", async () => {
      await Home(props(FILTERED));
      expect(loadCatalog).toHaveBeenCalledExactlyOnceWith({
        option: ["Kolor:czarne", "Rozmiar:42"],
        priceMin: "10000",
        priceMax: "25000",
        available: true,
        sort: "price_asc",
      });
    });

    it("ignores the phrase and the category of the search page: neither reaches the API nor the addresses", async () => {
      const markup = renderToStaticMarkup(await Home(props({ q: "kurtka", kategoria: "bieganie", sort: "nazwa" })));
      expect(loadCatalog).toHaveBeenCalledExactlyOnceWith({ sort: "name" });
      expect(markup).not.toContain("kurtka");
      expect(markup).not.toContain("kategoria");
      expect(markup).not.toContain("q=");
    });

    it("passes a price that is not whole zloty unchanged, so that the API's 400 becomes the invalid filter message", async () => {
      vi.mocked(loadCatalog).mockResolvedValue({ kind: "invalid-filter" });
      expect(renderToStaticMarkup(await Home(props({ "cena-od": "12,5" })))).toContain("Nieprawidłowy filtr");
      expect(loadCatalog).toHaveBeenCalledExactlyOnceWith({ priceMin: "12,5" });
    });

    it("links from the invalid filter message to the list without the malformed price", async () => {
      vi.mocked(loadCatalog).mockResolvedValue({ kind: "invalid-filter" });
      const markup = renderToStaticMarkup(await Home(props({ "cena-od": "12,5", o: "Kolor:czarne" })));
      expect(markup).toContain('href="/?o=Kolor%3Aczarne">Pokaż wyniki bez błędnej ceny</a>');
    });

    it("shows the invalid filter message without asking for products for an unknown sort or a dostepne other than 1", async () => {
      const queries: Query[] = [{ sort: "popularne" }, { dostepne: "0" }];
      for (const query of queries) {
        expect(renderToStaticMarkup(await Home(props(query)))).toContain("Nieprawidłowy filtr");
        expect(await generateMetadata(metaProps(query))).toMatchObject({ title: "Nieprawidłowy filtr | Worf", robots: { index: false } });
      }
      expect(loadCatalog).not.toHaveBeenCalled();
    });

    it("shows the filters in the page: active filters, sort and the pagination keep them", async () => {
      vi.mocked(loadFacets).mockResolvedValue(facetsOf(60));
      const markup = renderToStaticMarkup(await Home(props(FILTERED)));
      expect(markup).toContain("Usuń filtr: Kolor: czarne");
      expect(markup).toMatch(/<option[^>]*selected=""[^>]*>Cena rosnąco<\/option>/);
      expect(markup).toContain("/2?sort=cena-rosnaco&amp;cena-od=100&amp;cena-do=250&amp;dostepne=1&amp;o=Kolor%3Aczarne&amp;o=Rozmiar%3A42");
    });

  });

  describe("the content above the listing (the default state of the listing)", () => {
    // `sort=nazwa` is the default sort of `/` (a filter form without JavaScript always sends it).
    // `page` and `q` of the query are no parameters of the listing (the page is in the path): they do not leave the default state.
    const DEFAULT_STATES: Query[] = [{}, { utm_source: "x" }, { page: "2" }, { page: ["1", "2"], utm_source: "x" }, { q: "kurtka", kategoria: "bieganie" }, { sort: "nazwa" }, { sort: "nazwa", page: "1" }];
    const OTHER_STATES: Query[] = [
      { sort: "cena-rosnaco" },
      { sort: "cena-malejaco" },
      { sort: "nazwa", dostepne: "1" },
      { "cena-od": "100" },
      { "cena-do": "250" },
      { dostepne: "1" },
      { o: "Kolor:czarne" },
    ];
    const headings = (markup: string, level: number) => [...markup.matchAll(new RegExp(`<h${level}(?![^>]*dialog-title)[^>]*>(.*?)</h${level}>`, "g"))].map((match) => match[1]!.replace(/<[^>]*>/g, ""));
    // Only the images (React also writes a `<link rel="preload">` for a photo with priority).
    const priorityImages = (markup: string) => markup.match(/<img[^>]*fetchPriority="high"/gi)?.length ?? 0;

    it.each(DEFAULT_STATES)("shows the hero of the banner and a tile of every featured category for %j", async (query) => {
      const markup = renderToStaticMarkup(await Home(props(query)));
      expect(headings(markup, 1)).toEqual(["Worf"]);
      expect(headings(markup, 2)).toEqual(["Baner 1", "Działy", "Wszystkie produkty"]);
      expect(headings(markup, 3)).toEqual(["Bieganie", "Rower", "Produkt 1"]);
      expect(markup).toContain('href="/bieganie"');
      expect(markup).toContain('href="/rower"');
      expect(loadTree).toHaveBeenCalled();
    });

    it("keeps the count next to „Wszystkie produkty” and names the products with h3", async () => {
      const markup = renderToStaticMarkup(await Home(props()));
      expect(markup).toMatch(/<h2[^>]*>Wszystkie produkty<\/h2><\/div><p[^>]*>1 produkt<\/p>/);
      expect(headings(markup, 3).at(-1)).toBe("Produkt 1");
    });

    it.each(OTHER_STATES)("is only the listing for %j: h1 „Wszystkie produkty”, products in h2, no hero and no tiles", async (query) => {
      const markup = renderToStaticMarkup(await Home(props(query)));
      expect(headings(markup, 1)).toEqual(["Wszystkie produkty"]);
      expect(headings(markup, 2)).toEqual(["Produkt 1"]);
      expect(headings(markup, 3)).toEqual([]);
      expect(markup).not.toContain("Baner 1");
      expect(markup).not.toContain("<picture");
    });

    it("gives the loading priority only to the hero in the default state, and to the first tiles of the listing otherwise", async () => {
      vi.mocked(loadCatalog).mockResolvedValue(okPage(1, [makeProduct(1), makeProduct(2)]));
      expect(priorityImages(renderToStaticMarkup(await Home(props())))).toBe(1);
      expect(priorityImages(renderToStaticMarkup(await Home(props({ sort: "cena-rosnaco" }))))).toBe(2);
    });

    it("links the hero by the link of its banner", async () => {
      expect(renderToStaticMarkup(await Home(props()))).toContain('href="/baner-1"');
    });

    it("lists the featured categories only, and leaves out one the tree does not have", async () => {
      vi.mocked(loadContent).mockResolvedValue({ banners: [makeBanner(1)], sections: [], featuredCategoryIds: ["rower", "nie-ma", "bieganie"] });
      const markup = renderToStaticMarkup(await Home(props()));
      expect(headings(markup, 3)).toEqual(["Rower", "Bieganie", "Produkt 1"]);
      expect(markup).not.toContain("nie-ma");
    });

    it("shows the sections of the content as h2 with their products as h3, under the departments' circles", async () => {
      vi.mocked(loadContent).mockResolvedValue({ banners: [makeBanner(1)], sections: [makeSection(1, "new", { title: "Nowości" })], featuredCategoryIds: ["bieganie"] });
      const markup = renderToStaticMarkup(await Home(props()));
      expect(headings(markup, 2)).toEqual(["Baner 1", "Nowości", "Działy", "Wszystkie produkty"]);
      expect(markup).toContain('href="/?sort=najnowsze">Zobacz wszystkie');
      expect(loadSection).toHaveBeenCalledWith({ sort: "newest", perPage: 8 });
    });

    it("is only the listing without banners, featured categories and sections: the h1 „Wszystkie produkty”, no empty frame", async () => {
      vi.mocked(loadContent).mockResolvedValue({ banners: [], sections: [], featuredCategoryIds: [] });
      const markup = renderToStaticMarkup(await Home(props()));
      expect(headings(markup, 1)).toEqual(["Wszystkie produkty"]);
      expect(headings(markup, 2)).toEqual(["Produkt 1"]);
      expect(markup).not.toContain("home-hero");
    });

    it("keeps the departments and the listing without banners, with the name of the store as the h1 out of sight", async () => {
      vi.mocked(loadContent).mockResolvedValue({ banners: [], sections: [], featuredCategoryIds: ["bieganie"] });
      const markup = renderToStaticMarkup(await Home(props()));
      expect(headings(markup, 1)).toEqual(["Worf"]);
      expect(headings(markup, 2)).toEqual(["Działy", "Wszystkie produkty"]);
      expect(markup).not.toContain('aria-label="Działy sklepu"');
    });

    it("reads the content only in the default state", async () => {
      await Home(props({ sort: "cena-rosnaco" }));
      expect(loadContent).not.toHaveBeenCalled();
    });

    it("rejects when the content cannot be read, so the page is a 5xx that Varnish does not keep", async () => {
      vi.mocked(loadContent).mockRejectedValue(new Error("GET /api/v1/content/home failed with status 503."));
      await expect(Home(props())).rejects.toThrow(/503/);
    });

    it("has neither the hero nor the tiles on the invalid filter page", async () => {
      expect(renderToStaticMarkup(await Home(props({ sort: "popularne" })))).not.toContain("Baner 1");
    });
  });

  describe("structured data", () => {
    const jsonLdOf = (markup: string) =>
      [...markup.matchAll(/<script type="application\/ld\+json">(.*?)<\/script>/g)].map((match) => JSON.parse(match[1]!) as { "@type": string; name: string; url: string });
    const EXPECTED = [
      { "@context": "https://schema.org", "@type": "Organization", name: "Worf", url: "http://store.test/" },
      { "@context": "https://schema.org", "@type": "WebSite", name: "Worf", url: "http://store.test/" },
    ];

    it("has the Organization and the WebSite for a list with results", async () => {
      expect(jsonLdOf(renderToStaticMarkup(await Home(props())))).toEqual(EXPECTED);
    });

    it("has them for an empty list too", async () => {
      vi.mocked(loadCatalog).mockResolvedValue(okPage(1, []));
      vi.mocked(loadFacets).mockResolvedValue(facetsOf(0));
      const markup = renderToStaticMarkup(await Home(props()));
      expect(markup).toContain("application/ld+json");
      expect(jsonLdOf(markup)).toEqual(EXPECTED);
    });

    it("has them with a sort, filters and unknown parameters in the address", async () => {
      const queries: Query[] = [{ page: "2" }, { sort: "nazwa", dostepne: "1", o: "Kolor:czarne" }, { utm_source: "x" }];
      for (const query of queries) {
        expect(jsonLdOf(renderToStaticMarkup(await Home(props(query))))).toEqual(EXPECTED);
      }
    });

    it("builds the address on STORE_URL without a trailing slash", async () => {
      vi.stubEnv("STORE_URL", "http://store.test/");
      expect(jsonLdOf(renderToStaticMarkup(await Home(props())))).toEqual(EXPECTED);
    });

    it("is not on the invalid filter page", async () => {
      vi.mocked(loadCatalog).mockResolvedValue({ kind: "invalid-filter" });
      expect(renderToStaticMarkup(await Home(props({ "cena-od": "12,5" })))).not.toContain("ld+json");
      expect(renderToStaticMarkup(await Home(props({ sort: "popularne" })))).not.toContain("ld+json");
    });

    it("fails loudly without STORE_URL", async () => {
      vi.stubEnv("STORE_URL", "");
      await expect(Home(props()).then((page) => renderToStaticMarkup(page))).rejects.toThrow("STORE_URL");
    });
  });

  it("does not know `?category=<id>` any more: the parameter is dropped, the home page is listed", async () => {
    const markup = renderToStaticMarkup(await Home(props({ category: "buty" })));
    expect(loadCatalog).toHaveBeenCalledExactlyOnceWith({});
    expect(markup).toMatch(/<h1[^>]*>Worf<\/h1>/);
    expect(markup).toMatch(/<h2[^>]*>Baner 1<\/h2>/);
  });

  describe("generateMetadata", () => {
    it("loads the list for the first value of each repeated parameter", async () => {
      const metadata = await generateMetadata(metaProps({ sort: ["nazwa", "cena-rosnaco"], utm_source: "x" }));
      expect(loadCatalog).toHaveBeenCalledWith({ sort: "name" });
      expect(metadata).toMatchObject({ title: "Wszystkie produkty | Worf", robots: { index: false, follow: true }, alternates: { canonical: "http://store.test/" } });
    });

    it("has the canonical address of the home page, whatever `page` the query carries", async () => {
      expect(await generateMetadata(metaProps({ page: "2" }))).toMatchObject({ alternates: { canonical: "http://store.test/" } });
    });
  });
});

describe("Home page when a read fails", () => {
  it("rejects when the products cannot be loaded, so the page is a 5xx that Varnish does not keep", async () => {
    vi.mocked(loadCatalog).mockRejectedValue(new Error("catalog unavailable"));
    await expect(Home(props())).rejects.toThrow("catalog unavailable");
  });

  it("rejects when the category tree cannot be read, instead of a page without the menu", async () => {
    vi.mocked(loadTree).mockRejectedValue(new Error("GET /api/v1/categories failed with status 503."));
    await expect(Home(props())).rejects.toThrow(/503/);
  });
});
