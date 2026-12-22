// @vitest-environment jsdom
import { cleanup, render } from "@testing-library/react";
import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

// The page renders client components (filters, sort) that need a router; the tests only read their markup.
vi.mock("next/navigation", async (importOriginal) => ({ ...(await importOriginal<typeof import("next/navigation")>()), useRouter: () => ({ push: vi.fn() }) }));
vi.mock("@/catalog/load-catalog", () => ({ loadCatalogForRequest: vi.fn(), loadUncountedCatalogForRequest: vi.fn(), loadFacetsForRequest: vi.fn(), loadSimilarForRequest: vi.fn() }));
vi.mock("@/catalog/load-product", () => ({ loadProductForRequest: vi.fn() }));
vi.mock("@/catalog/category-tree", () => ({ loadCategoryTreeForRequest: vi.fn() }));
vi.mock("@/catalog/category-redirect", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/catalog/category-redirect")>()),
  loadCategoryRedirectForRequest: vi.fn(),
}));

import { loadCategoryRedirectForRequest as loadRedirect } from "@/catalog/category-redirect";
import { loadCategoryTreeForRequest as loadTree } from "@/catalog/category-tree";
import { EMPTY_FACETS, TREE, makeDetails, makeOffer, makeProduct, makeReviews, makeVariant } from "@/catalog/fixtures";
import { loadUncountedCatalogForRequest as loadCatalog, loadFacetsForRequest as loadFacets, loadSimilarForRequest as loadSimilar } from "@/catalog/load-catalog";
import { loadProductForRequest as loadProduct } from "@/catalog/load-product";
import CatalogPage, { generateMetadata } from "./page";

type Query = Record<string, string | string[]>;
const props = (path: string[], query: Query = {}) =>
  ({ params: Promise.resolve({ path }), searchParams: Promise.resolve(query) }) as unknown as Parameters<typeof CatalogPage>[0];
const metaProps = (path: string[], query: Query = {}) => props(path, query) as unknown as Parameters<typeof generateMetadata>[0];

const okPage = (page = 1, items = [makeProduct(1)]) => ({
  kind: "ok" as const,
  products: { items, page, perPage: 24, total: null, pageCount: null },
  offers: { [makeProduct(1).id]: makeOffer(1) },
});
const html = async (path: string[], query: Query = {}) => renderToStaticMarkup(await CatalogPage(props(path, query)));
const ldOf = (markup: string) => [...markup.matchAll(/<script type="application\/ld\+json">(.*?)<\/script>/g)].map((match) => JSON.parse(match[1]));
const digestOf = async (path: string[], query: Query = {}) => ((await CatalogPage(props(path, query)).catch((error: unknown) => error)) as { digest?: string }).digest;
const NOT_FOUND = "NEXT_HTTP_ERROR_FALLBACK;404";

// The listing reads its page without the count; the total of the same result set comes with the facets.
const givePage = (page: number, total: number, items = total === 0 ? [] : [makeProduct(1)]) => {
  vi.mocked(loadCatalog).mockResolvedValue(okPage(page, items));
  vi.mocked(loadFacets).mockResolvedValue({ ...EMPTY_FACETS, total, reachable: total });
};

beforeEach(() => {
  vi.mocked(loadTree).mockReset().mockResolvedValue(TREE);
  vi.mocked(loadCatalog).mockReset().mockResolvedValue(okPage());
  vi.mocked(loadFacets).mockReset().mockResolvedValue({ ...EMPTY_FACETS, total: 1, reachable: 1 });
  vi.mocked(loadSimilar).mockReset().mockResolvedValue({ products: [], offers: {} });
  vi.mocked(loadRedirect).mockReset().mockResolvedValue(null);
  vi.mocked(loadProduct).mockReset();
  vi.stubEnv("STORE_URL", "http://store.test");
});

afterEach(() => {
  cleanup();
  vi.unstubAllEnvs();
});

const ok = (details = makeDetails(1), offer = makeOffer(1)) => ({ kind: "ok" as const, details, offer, reviews: makeReviews() });

describe("the product page /p<id>-<slug>", () => {
  it("loads the product by the public id of the address", async () => {
    vi.mocked(loadProduct).mockResolvedValue(ok(makeDetails(123, { slug: "buty-asfalt" })));
    await CatalogPage(props(["p123-buty-asfalt"]));
    expect(loadProduct).toHaveBeenCalledWith("123");
  });

  it("reads the similar products by the public id of the address, once, and hands them to the page", async () => {
    const details = makeDetails(123, { slug: "buty-asfalt" });
    vi.mocked(loadProduct).mockResolvedValue(ok(details));
    const similar = { products: [makeProduct(5)], offers: { [makeProduct(5).id]: makeOffer(5) } };
    vi.mocked(loadSimilar).mockResolvedValue(similar);
    const element = await CatalogPage(props(["p123-buty-asfalt"]));
    expect(loadSimilar).toHaveBeenCalledExactlyOnceWith("123");
    expect(JSON.stringify(element)).toContain(makeProduct(5).id);
  });

  it("starts the read of the similar products before the product is read", async () => {
    let release!: (product: ReturnType<typeof ok>) => void;
    vi.mocked(loadProduct).mockReturnValue(new Promise((resolve) => (release = resolve)));
    const rendering = CatalogPage(props(["p1-produkt-1"]));
    await vi.waitFor(() => expect(loadProduct).toHaveBeenCalled());
    expect(loadSimilar).toHaveBeenCalledWith("1");
    release(ok());
    await rendering;
  });

  it("answers 404 also when the started read of the similar products fails", async () => {
    vi.mocked(loadProduct).mockResolvedValue({ kind: "not-found" });
    vi.mocked(loadSimilar).mockRejectedValue(new Error("boom"));
    expect(await digestOf(["p999-nie-ma"])).toBe(NOT_FOUND);
  });

  it("redirects permanently (308) to the canonical address for a wrong or missing slug, keeping the query", async () => {
    vi.mocked(loadProduct).mockResolvedValue(ok(makeDetails(123, { slug: "buty-asfalt" })));
    expect(await digestOf(["p123-stare-buty"], { utm: "x" })).toBe("NEXT_REDIRECT;replace;/p123-buty-asfalt?utm=x;308;");
    expect(await digestOf(["p123"])).toBe("NEXT_REDIRECT;replace;/p123-buty-asfalt;308;");
  });

  it("does not redirect the canonical address", async () => {
    vi.mocked(loadProduct).mockResolvedValue(ok(makeDetails(123, { slug: "buty-asfalt" })));
    expect(await digestOf(["p123-buty-asfalt"])).toBeUndefined();
  });

  it("renders the Next.js 404 for an unknown product", async () => {
    vi.mocked(loadProduct).mockResolvedValue({ kind: "not-found" });
    expect(await digestOf(["p999-nie-ma"])).toBe(NOT_FOUND);
  });

  it("does not catch a failing detail or offer: the error reaches app/error.tsx", async () => {
    vi.mocked(loadProduct).mockRejectedValue(new Error("GET /api/v1/product-offers failed with status 503."));
    await expect(CatalogPage(props(["p1-produkt-1"]))).rejects.toThrow("status 503");
  });

  it("fails (the error page) when the category tree of the header cannot be read, so Varnish keeps no page without the menu", async () => {
    vi.mocked(loadProduct).mockResolvedValue(ok());
    vi.mocked(loadTree).mockRejectedValue(new Error("GET /api/v1/categories failed with status 503."));
    await expect(CatalogPage(props(["p1-produkt-1"]))).rejects.toThrow("status 503");
  });

  it("renders the name of the product and two JSON-LD scripts: Product and BreadcrumbList", async () => {
    vi.mocked(loadProduct).mockResolvedValue(ok());
    const { container } = render(await CatalogPage(props(["p1-produkt-1"])));
    expect(container.querySelector("h1")?.textContent).toBe("Produkt 1");
    const scripts = [...container.querySelectorAll('script[type="application/ld+json"]')].map((script) => JSON.parse(script.textContent ?? ""));
    expect(scripts.map((data) => data["@type"])).toEqual(["Product", "BreadcrumbList"]);
    expect(scripts[0].url).toBe("http://store.test/p1-produkt-1");
    expect(scripts[1].itemListElement[0].item).toBe("http://store.test/");
  });

  it("escapes < in the JSON-LD of a product whose texts contain markup", async () => {
    const details = makeDetails(1, { name: "</script><img src=x onerror=alert(1)>", shortDescription: "a < b" });
    vi.mocked(loadProduct).mockResolvedValue(ok(details));
    const { container } = render(await CatalogPage(props(["p1-produkt-1"])));
    for (const script of container.querySelectorAll('script[type="application/ld+json"]')) {
      expect(script.innerHTML).not.toContain("<");
    }
    expect(container.querySelector("img[src=x]")).toBeNull();
  });

  it("puts an offer in the JSON-LD only for the variants with a price", async () => {
    const offer = makeOffer(1, {
      variants: [makeVariant(1, 1, { label: "a", gross: 1000 }), makeVariant(1, 2, { label: "b", gross: null, purchasable: false })],
    });
    vi.mocked(loadProduct).mockResolvedValue(ok(makeDetails(1), offer));
    const { container } = render(await CatalogPage(props(["p1-produkt-1"])));
    const product = JSON.parse(container.querySelector('script[type="application/ld+json"]')?.textContent ?? "");
    expect(product.offers.map((entry: { name: string }) => entry.name)).toEqual(["a"]);
  });

  it("fails loudly without STORE_URL", async () => {
    vi.stubEnv("STORE_URL", "");
    vi.mocked(loadProduct).mockResolvedValue(ok());
    await expect(CatalogPage(props(["p1-produkt-1"]))).rejects.toThrow("STORE_URL");
  });

  it("builds the metadata (title, description, canonical address, Open Graph) from the details", async () => {
    vi.mocked(loadProduct).mockResolvedValue(ok(makeDetails(1, { name: "Buty Asfalt", shortDescription: "Lekkie buty." })));
    expect(await generateMetadata(metaProps(["p1-produkt-1"]))).toMatchObject({
      title: "Buty Asfalt | Worf",
      description: "Lekkie buty.",
      alternates: { canonical: "http://store.test/p1-produkt-1" },
      openGraph: { images: [{ url: "http://imgproxy.test/a1-1600/plain.webp" }] },
    });
  });

  it("leaves the 404 and the redirect to the page: the metadata is empty", async () => {
    vi.mocked(loadProduct).mockResolvedValue({ kind: "not-found" });
    expect(await generateMetadata(metaProps(["p999-nie-ma"]))).toEqual({});
    vi.mocked(loadProduct).mockResolvedValue(ok());
    expect(await generateMetadata(metaProps(["p1-inny"]))).toEqual({});
  });

  it("does not catch a failing detail or offer in the metadata", async () => {
    vi.mocked(loadProduct).mockRejectedValue(new Error("boom"));
    await expect(generateMetadata(metaProps(["p1-produkt-1"]))).rejects.toThrow("boom");
  });
});

describe("the pages of the list of all products /<n>", () => {
  it("asks the API for the page and shows the listing without the hero", async () => {
    givePage(2, 60);
    const markup = await html(["2"]);
    expect(loadCatalog).toHaveBeenCalledWith({ page: "2" });
    expect(markup).toMatch(/<h1[^>]*>Wszystkie produkty<\/h1>/);
    expect(markup).not.toContain("home-hero");
    expect(markup).toContain('href="/3"');
    expect(markup).toContain('href="/"');
  });

  it("answers 404 for a page past the last one", async () => {
    givePage(1, 24);
    expect(await digestOf(["2"])).toBe(NOT_FOUND);
    expect(await generateMetadata(metaProps(["2"]))).toEqual({});
  });

  it("answers 404 for a page number that is no page (zero, a leading zero, more than 9 digits)", async () => {
    for (const segment of ["0", "02", "1234567890"]) expect(await digestOf([segment]), segment).toBe(NOT_FOUND);
    expect(loadCatalog).not.toHaveBeenCalled();
  });

  it("redirects /1 permanently (308) to / keeping the query", async () => {
    expect(await digestOf(["1"], { sort: "nazwa" })).toBe("NEXT_REDIRECT;replace;/?sort=nazwa;308;");
    expect(loadCatalog).not.toHaveBeenCalled();
  });
});

describe("the category page", () => {
  it("lists the products of the category found by the slug path, asking the API for its id and the page", async () => {
    givePage(2, 60);
    await html(["bieganie", "buty", "2"]);
    expect(loadCatalog).toHaveBeenCalledWith({ category: "buty", page: "2" });
  });

  it("does not read `page` of the query: the page is in the path", async () => {
    await html(["bieganie", "buty"], { page: ["2", "3"] });
    expect(loadCatalog).toHaveBeenCalledWith({ category: "buty" });
  });

  it("resolves a department and a third level category too", async () => {
    await html(["bieganie"]);
    expect(loadCatalog).toHaveBeenLastCalledWith({ category: "bieganie" });
    await html(["bieganie", "buty", "trailowe"]);
    expect(loadCatalog).toHaveBeenLastCalledWith({ category: "trailowe" });
  });

  it("answers 404 for a path that is not in the tree, without asking for products", async () => {
    for (const path of [["nie-ma"], ["bieganie", "kaski"], ["buty"], ["bieganie", "buty", "trailowe", "dalej"]]) {
      expect(await digestOf(path), path.join("/")).toBe(NOT_FOUND);
    }
    expect(loadCatalog).not.toHaveBeenCalled();
  });

  it("answers 404 for a path that is no slug path (upper case, a space, deeper than the tree)", async () => {
    for (const path of [["Bieganie"], ["bieganie", "a b"], ["a", "b", "c", "d", "e"]]) {
      expect(await digestOf(path), path.join("/")).toBe(NOT_FOUND);
    }
    expect(loadCatalog).not.toHaveBeenCalled();
    expect(loadRedirect).not.toHaveBeenCalled();
  });

  it("answers 404 when the API no longer knows the category", async () => {
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "unknown-category" });
    expect(await digestOf(["bieganie", "buty"])).toBe(NOT_FOUND);
  });

  it("answers 404 for a page past the last one, in the page and in the metadata", async () => {
    givePage(5, 60);
    expect(await digestOf(["bieganie", "buty", "5"])).toBe(NOT_FOUND);
    expect(await generateMetadata(metaProps(["bieganie", "buty", "5"]))).toEqual({});
  });

  it("keeps an empty first page (200) and the last existing page", async () => {
    givePage(1, 0);
    expect(await digestOf(["bieganie", "buty"])).toBeUndefined();
    givePage(3, 72);
    expect(await digestOf(["bieganie", "buty", "3"])).toBeUndefined();
  });

  it("redirects /<path>/1 permanently (308) to the path without the number, keeping the query", async () => {
    expect(await digestOf(["bieganie", "buty", "1"], { sort: "cena-rosnaco", o: ["Kolor:czarne"] })).toBe(
      "NEXT_REDIRECT;replace;/bieganie/buty?sort=cena-rosnaco&o=Kolor%3Aczarne;308;",
    );
    expect(loadCatalog).not.toHaveBeenCalled();
  });

  it("reads the products only after the tree (it needs the id of the category)", async () => {
    let release!: (tree: typeof TREE) => void;
    vi.mocked(loadTree).mockReturnValue(new Promise((resolve) => (release = resolve)));
    const rendering = CatalogPage(props(["bieganie", "buty"]));
    await vi.waitFor(() => expect(loadTree).toHaveBeenCalled());
    expect(loadCatalog).not.toHaveBeenCalled();
    release(TREE);
    await rendering;
    expect(loadCatalog).toHaveBeenCalledWith({ category: "buty" });
  });

  it("fails (the error page) when the tree cannot be read", async () => {
    vi.mocked(loadTree).mockRejectedValue(new Error("GET /api/v1/categories failed with status 503."));
    await expect(CatalogPage(props(["bieganie"]))).rejects.toThrow(/503/);
  });

  it("shows the breadcrumbs with the categories of the path linked and the last one as text, the title and the count", async () => {
    const markup = await html(["bieganie", "buty"]);
    expect(markup).toMatch(/<a[^>]*href="\/"[^>]*>Wszystkie produkty<\/a>/);
    expect(markup).toContain('href="/bieganie">Bieganie</a>');
    expect(markup).toMatch(/<span aria-current="page"[^>]*>Buty<\/span>/);
    expect(markup).not.toContain('href="/bieganie/buty">Buty</a>');
    expect(markup).toMatch(/<h1[^>]*>Buty<\/h1><p[^>]*>1 produkt<\/p>/);
  });

  it("paginates under the category address, the first page without a number", async () => {
    givePage(2, 60);
    const markup = await html(["bieganie", "buty", "2"]);
    expect(markup).toContain('href="/bieganie/buty/3"');
    expect(markup).toContain('href="/bieganie/buty"');
  });

  it("writes a JSON-LD BreadcrumbList with absolute addresses", async () => {
    expect(ldOf(await html(["bieganie", "buty"]))).toEqual([
      {
        "@context": "https://schema.org",
        "@type": "BreadcrumbList",
        itemListElement: [
          { "@type": "ListItem", position: 1, name: "Wszystkie produkty", item: "http://store.test/" },
          { "@type": "ListItem", position: 2, name: "Bieganie", item: "http://store.test/bieganie" },
          { "@type": "ListItem", position: 3, name: "Buty", item: "http://store.test/bieganie/buty" },
        ],
      },
    ]);
  });

  it("fails loudly without STORE_URL", async () => {
    vi.stubEnv("STORE_URL", "");
    await expect(CatalogPage(props(["bieganie"]))).rejects.toThrow("STORE_URL");
  });

  it("links from the invalid filter message back to the category without the malformed price, keeping the rest", async () => {
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "invalid-filter" });
    const markup = await html(["bieganie", "buty"], { "cena-od": "99,50", sort: "nazwa", o: ["Kolor:czarne"] });
    expect(markup).toContain("Nieprawidłowy filtr");
    expect(markup).toContain('href="/bieganie/buty?sort=nazwa&amp;o=Kolor%3Aczarne">Pokaż wyniki bez błędnej ceny</a>');
  });

  it("links from the invalid filter message back to the category without its filters and sort for any other cause", async () => {
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "invalid-filter" });
    const markup = await html(["bieganie", "buty"], { sort: "nazwa", o: ["Kolor:czarne"] });
    expect(markup).toContain('href="/bieganie/buty">Pokaż wyniki bez filtrów</a>');
  });

  it("builds the canonical address of a later page from the path", async () => {
    givePage(2, 60);
    expect(await generateMetadata(metaProps(["bieganie", "buty", "2"]))).toMatchObject({ alternates: { canonical: "http://store.test/bieganie/buty/2" } });
  });
});

describe("an old category address", () => {
  it("redirects permanently (308) to the current address, keeping every parameter in its order", async () => {
    vi.mocked(loadRedirect).mockResolvedValue("bieganie/buty-sportowe");
    expect(await digestOf(["bieganie", "buty-stare"], { sort: "cena-rosnaco", o: ["Kolor:czarne", "Kolor:biały"], utm: "x" })).toBe(
      "NEXT_REDIRECT;replace;/bieganie/buty-sportowe?sort=cena-rosnaco&o=Kolor%3Aczarne&o=Kolor%3Abia%C5%82y&utm=x;308;",
    );
    expect(loadRedirect).toHaveBeenCalledExactlyOnceWith("bieganie/buty-stare");
    expect(loadCatalog).not.toHaveBeenCalled();
  });

  it("keeps the page number of the old address in the path of the new one", async () => {
    vi.mocked(loadRedirect).mockResolvedValue("bieganie/buty-sportowe");
    expect(await digestOf(["bieganie", "buty-stare", "3"], { sort: "nazwa" })).toBe("NEXT_REDIRECT;replace;/bieganie/buty-sportowe/3?sort=nazwa;308;");
    expect(loadRedirect).toHaveBeenCalledExactlyOnceWith("bieganie/buty-stare");
  });

  it("redirects to the address without a query when the old one had none", async () => {
    vi.mocked(loadRedirect).mockResolvedValue("rower");
    expect(await digestOf(["cykl"])).toBe("NEXT_REDIRECT;replace;/rower;308;");
  });

  it("answers 404 when the API knows no such address", async () => {
    expect(await digestOf(["nie-ma", "2"])).toBe(NOT_FOUND);
    expect(loadRedirect).toHaveBeenCalledExactlyOnceWith("nie-ma");
  });

  it("fails (the error page) when the redirect cannot be read", async () => {
    vi.mocked(loadRedirect).mockRejectedValue(new Error("GET /api/v1/categories/redirect failed with status 503."));
    await expect(CatalogPage(props(["nie-ma"]))).rejects.toThrow(/503/);
  });

  it("does not ask for a redirect for a path that is in the tree, also when the list is unknown to the API", async () => {
    await html(["bieganie", "buty"]);
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "unknown-category" });
    expect(await digestOf(["bieganie", "buty"])).toBe(NOT_FOUND);
    expect(loadRedirect).not.toHaveBeenCalled();
  });

  it("leaves the redirect to the page: the metadata is empty and does not read the products", async () => {
    vi.mocked(loadRedirect).mockResolvedValue("rower");
    expect(await generateMetadata(metaProps(["cykl"]))).toEqual({});
    expect(await generateMetadata(metaProps(["nie-ma"]))).toEqual({});
    expect(loadCatalog).not.toHaveBeenCalled();
  });
});

describe("filters and sorting on the category page", () => {
  const FILTERED: Query = { sort: "cena-malejaco", "cena-od": "100", dostepne: "1", o: ["Kolor:czarne"] };

  it("asks the API for the category, the sort, the filters and the page of the path", async () => {
    givePage(3, 100);
    await html(["bieganie", "buty", "3"], FILTERED);
    expect(loadCatalog).toHaveBeenCalledExactlyOnceWith({
      category: "buty",
      option: ["Kolor:czarne"],
      priceMin: "10000",
      available: true,
      sort: "price_desc",
      page: "3",
    });
  });

  it("ignores the phrase and the category of the search page", async () => {
    const markup = await html(["bieganie", "buty"], { q: "kurtka", kategoria: "rower" });
    expect(loadCatalog).toHaveBeenCalledExactlyOnceWith({ category: "buty" });
    expect(markup).not.toContain("kurtka");
    expect(markup).not.toContain("kategoria");
  });

  it("shows the invalid filter message without asking for products for an unknown sort, after the 404 check of the path", async () => {
    expect(await html(["bieganie", "buty"], { sort: "popularne" })).toContain("Nieprawidłowy filtr");
    expect(loadCatalog).not.toHaveBeenCalled();
    expect(await digestOf(["nie-ma"], { sort: "popularne" })).toBe(NOT_FOUND);
  });

  it("keeps the filters in the pagination under the category address, the page in the path", async () => {
    givePage(3, 100);
    const markup = await html(["bieganie", "buty", "3"], FILTERED);
    expect(markup).toContain("/bieganie/buty/4?sort=cena-malejaco&amp;cena-od=100&amp;dostepne=1&amp;o=Kolor%3Aczarne");
  });

  it("keeps the JSON-LD BreadcrumbList on a filtered page", async () => {
    expect(ldOf(await html(["bieganie", "buty"], FILTERED))).toHaveLength(1);
  });

  it("is noindex with the plain page as canonical for a filtered one", async () => {
    givePage(2, 60);
    expect(await generateMetadata(metaProps(["bieganie", "buty", "2"], FILTERED))).toMatchObject({
      robots: { index: false, follow: true },
      alternates: { canonical: "http://store.test/bieganie/buty" },
    });
  });
});

describe("generateMetadata of the category page", () => {
  it("leaves the 404 of an unknown path or category to the page", async () => {
    expect(await generateMetadata(metaProps(["nie-ma"]))).toEqual({});
    expect(loadCatalog).not.toHaveBeenCalled();
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "unknown-category" });
    expect(await generateMetadata(metaProps(["bieganie"]))).toEqual({});
  });
});

describe("the category page when a catalog read fails", () => {
  it("rejects when the products or their offers cannot be loaded, so the page is a 5xx that Varnish does not keep", async () => {
    vi.mocked(loadCatalog).mockRejectedValue(new Error("catalog unavailable"));
    await expect(CatalogPage(props(["bieganie", "buty"]))).rejects.toThrow("catalog unavailable");
  });

  it("rejects in the metadata too, so the failure is not cached as a page", async () => {
    vi.mocked(loadCatalog).mockRejectedValue(new Error("catalog unavailable"));
    await expect(generateMetadata(metaProps(["bieganie", "buty"]))).rejects.toThrow("catalog unavailable");
  });
});
