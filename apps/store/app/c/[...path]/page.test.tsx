import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

// The page renders client components (filters, sort) that need a router; the tests only read their markup.
vi.mock("next/navigation", async (importOriginal) => ({ ...(await importOriginal<typeof import("next/navigation")>()), useRouter: () => ({ push: vi.fn() }) }));
vi.mock("@/catalog/load-catalog", () => ({ loadCatalogForRequest: vi.fn() }));
vi.mock("@/catalog/category-tree", () => ({ loadCategoryTreeForRequest: vi.fn() }));
vi.mock("@/catalog/category-redirect", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/catalog/category-redirect")>()),
  loadCategoryRedirectForRequest: vi.fn(),
}));

import { loadCategoryRedirectForRequest as loadRedirect } from "@/catalog/category-redirect";
import { loadCategoryTreeForRequest as loadTree } from "@/catalog/category-tree";
import { EMPTY_FACETS, TREE, makeOffer, makeProduct, node } from "@/catalog/fixtures";
import { loadCatalogForRequest as loadCatalog } from "@/catalog/load-catalog";
import CategoryPage, { generateMetadata } from "./page";

type Query = Record<string, string | string[]>;
const props = (path: string[], query: Query = {}) =>
  ({ params: Promise.resolve({ path }), searchParams: Promise.resolve(query) }) as unknown as Parameters<typeof CategoryPage>[0];
const metaProps = (path: string[], query: Query = {}) => props(path, query) as unknown as Parameters<typeof generateMetadata>[0];

const okPage = (page = 1, total = 1) => ({
  kind: "ok" as const,
  products: { items: [makeProduct(1)], page, perPage: 24, total, pageCount: Math.ceil(total / 24), facets: EMPTY_FACETS },
  offers: { [makeProduct(1).id]: makeOffer(1) },
  offersFailed: false,
});
const html = async (path: string[], query: Query = {}) => renderToStaticMarkup(await CategoryPage(props(path, query)));
const ldOf = (markup: string) => [...markup.matchAll(/<script type="application\/ld\+json">(.*?)<\/script>/g)].map((match) => JSON.parse(match[1]));

beforeEach(() => {
  vi.mocked(loadTree).mockReset().mockResolvedValue(TREE);
  vi.mocked(loadCatalog).mockReset().mockResolvedValue(okPage());
  vi.mocked(loadRedirect).mockReset().mockResolvedValue(null);
  vi.stubEnv("STORE_URL", "http://store.test");
});

afterEach(() => {
  vi.unstubAllEnvs();
});

describe("the category page", () => {
  it("lists the products of the category found by the slug path, asking the API for its id and the page", async () => {
    await html(["bieganie", "buty"], { page: ["2", "3"] });
    expect(loadCatalog).toHaveBeenCalledWith({ category: "buty", page: "2" });
  });

  it("resolves a department and a third level category too", async () => {
    await html(["bieganie"]);
    expect(loadCatalog).toHaveBeenLastCalledWith({ category: "bieganie" });
    await html(["bieganie", "buty", "trailowe"]);
    expect(loadCatalog).toHaveBeenLastCalledWith({ category: "trailowe" });
  });

  it("answers 404 for a path that is not in the tree, without asking for products", async () => {
    for (const path of [["nie-ma"], ["bieganie", "kaski"], ["buty"], ["bieganie", "buty", "trailowe", "dalej"]]) {
      const failure = await CategoryPage(props(path)).catch((error: unknown) => error);
      expect(failure).toMatchObject({ digest: "NEXT_HTTP_ERROR_FALLBACK;404" });
    }
    expect(loadCatalog).not.toHaveBeenCalled();
  });

  it("answers 404 when the API no longer knows the category", async () => {
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "unknown-category" });
    const failure = await CategoryPage(props(["bieganie", "buty"])).catch((error: unknown) => error);
    expect(failure).toMatchObject({ digest: "NEXT_HTTP_ERROR_FALLBACK;404" });
  });

  it("reads the products only after the tree (it needs the id of the category)", async () => {
    let release!: (tree: typeof TREE) => void;
    vi.mocked(loadTree).mockReturnValue(new Promise((resolve) => (release = resolve)));
    const rendering = CategoryPage(props(["bieganie", "buty"]));
    await vi.waitFor(() => expect(loadTree).toHaveBeenCalled());
    expect(loadCatalog).not.toHaveBeenCalled();
    release(TREE);
    await rendering;
    expect(loadCatalog).toHaveBeenCalledWith({ category: "buty" });
  });

  it("fails (the error page) when the tree cannot be read", async () => {
    vi.mocked(loadTree).mockRejectedValue(new Error("GET /api/v1/categories failed with status 503."));
    await expect(CategoryPage(props(["bieganie"]))).rejects.toThrow(/503/);
  });

  it("shows the breadcrumbs with the categories of the path linked and the last one as text, the title and the count", async () => {
    const markup = await html(["bieganie", "buty"]);
    expect(markup).toContain('<a class="underline-offset-4 hover:underline" href="/">Wszystkie produkty</a>');
    expect(markup).toContain('href="/c/bieganie">Bieganie</a>');
    expect(markup).toContain('<span aria-current="page">Buty</span>');
    expect(markup).not.toContain('href="/c/bieganie/buty">Buty</a>');
    expect(markup).toMatch(/<h1[^>]*>Buty<\/h1><p[^>]*>1 produkt<\/p>/);
  });

  it("paginates under the category address", async () => {
    vi.mocked(loadCatalog).mockResolvedValue(okPage(2, 60));
    const markup = await html(["bieganie", "buty"], { page: "2" });
    expect(markup).toContain('href="/c/bieganie/buty?page=3"');
    expect(markup).toContain('href="/c/bieganie/buty"');
  });

  it("writes a JSON-LD BreadcrumbList with absolute addresses", async () => {
    expect(ldOf(await html(["bieganie", "buty"]))).toEqual([
      {
        "@context": "https://schema.org",
        "@type": "BreadcrumbList",
        itemListElement: [
          { "@type": "ListItem", position: 1, name: "Wszystkie produkty", item: "http://store.test/" },
          { "@type": "ListItem", position: 2, name: "Bieganie", item: "http://store.test/c/bieganie" },
          { "@type": "ListItem", position: 3, name: "Buty", item: "http://store.test/c/bieganie/buty" },
        ],
      },
    ]);
  });

  it("encodes < in the JSON-LD like the product page, so a category name cannot close the script element", async () => {
    vi.mocked(loadTree).mockResolvedValue([node("x", "A</script><b>")]);
    const markup = await html(["x"]);
    expect(markup.match(/<\/script>/g)).toHaveLength(1);
    expect(markup).toContain("\\u003c/script>");
    expect(ldOf(markup)[0].itemListElement[1].name).toBe("A</script><b>");
  });

  it("fails loudly without STORE_URL", async () => {
    vi.stubEnv("STORE_URL", "");
    await expect(CategoryPage(props(["bieganie"]))).rejects.toThrow("STORE_URL");
  });

  it("shows the invalid filter message (not a 404) for a page number the API rejects", async () => {
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "invalid-filter" });
    const markup = await html(["bieganie", "buty"], { page: "abc" });
    expect(markup).toContain("Nieprawidłowy filtr");
    expect(markup).toContain('href="/">Zobacz cały katalog</a>');
  });

  it("links from the invalid filter message back to the category without the malformed price, keeping the rest", async () => {
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "invalid-filter" });
    const markup = await html(["bieganie", "buty"], { "cena-od": "99,50", sort: "nazwa", o: ["Kolor:czarne"] });
    expect(markup).toContain('href="/c/bieganie/buty?sort=nazwa&amp;o=Kolor%3Aczarne">Pokaż wyniki bez błędnej ceny</a>');
  });

  it("links from the invalid filter message back to the category without its filters and sort for any other cause", async () => {
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "invalid-filter" });
    const markup = await html(["bieganie", "buty"], { page: "abc", sort: "nazwa", o: ["Kolor:czarne"] });
    expect(markup).toContain('href="/c/bieganie/buty">Pokaż wyniki bez filtrów</a>');
  });
});

describe("an old category address", () => {
  const digestOf = async (path: string[], query: Query = {}) => ((await CategoryPage(props(path, query)).catch((error: unknown) => error)) as { digest?: string }).digest;

  it("redirects permanently (308) to the current address, keeping every parameter in its order", async () => {
    vi.mocked(loadRedirect).mockResolvedValue("bieganie/buty-sportowe");
    expect(await digestOf(["bieganie", "buty-stare"], { sort: "cena-rosnaco", o: ["Kolor:czarne", "Kolor:biały"], page: "2", utm: "x" })).toBe(
      "NEXT_REDIRECT;replace;/c/bieganie/buty-sportowe?sort=cena-rosnaco&o=Kolor%3Aczarne&o=Kolor%3Abia%C5%82y&page=2&utm=x;308;",
    );
    expect(loadRedirect).toHaveBeenCalledExactlyOnceWith("bieganie/buty-stare");
    expect(loadCatalog).not.toHaveBeenCalled();
  });

  it("redirects to the address without a query when the old one had none", async () => {
    vi.mocked(loadRedirect).mockResolvedValue("rower");
    expect(await digestOf(["cykl"])).toBe("NEXT_REDIRECT;replace;/c/rower;308;");
  });

  it("answers 404 when the API knows no such address", async () => {
    expect(await digestOf(["nie-ma"], { page: "2" })).toBe("NEXT_HTTP_ERROR_FALLBACK;404");
    expect(loadRedirect).toHaveBeenCalledExactlyOnceWith("nie-ma");
  });

  it("fails (the error page) when the redirect cannot be read", async () => {
    vi.mocked(loadRedirect).mockRejectedValue(new Error("GET /api/v1/categories/redirect failed with status 503."));
    await expect(CategoryPage(props(["nie-ma"]))).rejects.toThrow(/503/);
  });

  it("does not ask for a redirect for a path that is in the tree, also when the list is unknown to the API", async () => {
    await html(["bieganie", "buty"]);
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "unknown-category" });
    expect(await digestOf(["bieganie", "buty"])).toBe("NEXT_HTTP_ERROR_FALLBACK;404");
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
  const FILTERED: Query = { sort: "cena-malejaco", "cena-od": "100", dostepne: "1", o: ["Kolor:czarne"], page: "3" };

  it("asks the API for the category, the sort, the filters and the page", async () => {
    await html(["bieganie", "buty"], FILTERED);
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
    const failure = await CategoryPage(props(["nie-ma"], { sort: "popularne" })).catch((error: unknown) => error);
    expect(failure).toMatchObject({ digest: "NEXT_HTTP_ERROR_FALLBACK;404" });
  });

  it("keeps the filters in the pagination under the category address", async () => {
    vi.mocked(loadCatalog).mockResolvedValue(okPage(3, 100));
    const markup = await html(["bieganie", "buty"], FILTERED);
    expect(markup).toContain("/c/bieganie/buty?sort=cena-malejaco&amp;cena-od=100&amp;dostepne=1&amp;o=Kolor%3Aczarne&amp;page=4");
  });

  it("is noindex, follow with the category address as canonical, without the page, for a sort or a filter", async () => {
    expect(await generateMetadata(metaProps(["bieganie", "buty"], FILTERED))).toMatchObject({
      robots: { index: false, follow: true },
      alternates: { canonical: "http://store.test/c/bieganie/buty" },
    });
    expect(await generateMetadata(metaProps(["bieganie", "buty"], { o: "Kolor:czarne" }))).toMatchObject({ robots: { index: false, follow: true } });
  });

  it("keeps the JSON-LD BreadcrumbList on a filtered page", async () => {
    expect(ldOf(await html(["bieganie", "buty"], FILTERED))).toHaveLength(1);
  });
});

describe("generateMetadata of the category page", () => {
  it("titles the page with the category name and makes the category address canonical, with the page above 1", async () => {
    vi.mocked(loadCatalog).mockResolvedValue(okPage(2, 60));
    expect(await generateMetadata(metaProps(["bieganie", "buty"], { page: ["2", "3"], utm_source: "x" }))).toMatchObject({
      title: "Buty – strona 2 | Worf",
      description: "Produkty z kategorii Buty w sklepie Worf.",
      alternates: { canonical: "http://store.test/c/bieganie/buty?page=2" },
    });
    expect(loadCatalog).toHaveBeenCalledWith({ category: "buty", page: "2" });
  });

  it("has the plain category address as canonical on the first page", async () => {
    expect(await generateMetadata(metaProps(["bieganie", "buty"]))).toMatchObject({
      title: "Buty | Worf",
      alternates: { canonical: "http://store.test/c/bieganie/buty" },
    });
  });

  it("marks an empty page beyond the range and an invalid page number noindex", async () => {
    vi.mocked(loadCatalog).mockResolvedValue({ ...okPage(99), products: { items: [], page: 99, perPage: 24, total: 3, pageCount: 1, facets: EMPTY_FACETS } });
    expect(await generateMetadata(metaProps(["bieganie"], { page: "99" }))).toMatchObject({ robots: { index: false } });
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "invalid-filter" });
    expect(await generateMetadata(metaProps(["bieganie"], { page: "abc" }))).toMatchObject({
      robots: { index: false },
      alternates: { canonical: "http://store.test/c/bieganie" },
    });
  });

  it("leaves the 404 of an unknown path or category to the page", async () => {
    expect(await generateMetadata(metaProps(["nie-ma"]))).toEqual({});
    expect(loadCatalog).not.toHaveBeenCalled();
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "unknown-category" });
    expect(await generateMetadata(metaProps(["bieganie"]))).toEqual({});
  });

  it("fails loudly without STORE_URL", async () => {
    vi.stubEnv("STORE_URL", "");
    await expect(generateMetadata(metaProps(["bieganie"]))).rejects.toThrow("STORE_URL");
  });
});

describe("the category page when the products cannot be loaded now", () => {
  beforeEach(() => {
    vi.mocked(loadCatalog).mockResolvedValue({ kind: "unavailable" });
  });

  it("keeps the title and the breadcrumbs, says it in a live region and links to the same address again", async () => {
    const markup = await html(["bieganie", "buty"], { sort: "cena-rosnaco", page: "2" });
    expect(markup).toContain('data-catalog-state="unavailable"');
    expect(markup).toMatch(/<h1[^>]*>Buty<\/h1>/);
    expect(markup).toContain('href="/c/bieganie"');
    expect(markup).toMatch(/<p[^>]*role="status"[^>]*>Nie udało się teraz wczytać produktów\. Spróbuj ponownie za chwilę\.<\/p>/);
    expect(markup).toContain('href="/c/bieganie/buty?sort=cena-rosnaco&amp;page=2"');
    expect(markup).toContain(">Spróbuj ponownie</a>");
  });

  it("shows no list, no filters and no pagination", async () => {
    const markup = await html(["bieganie", "buty"]);
    expect(markup).not.toContain('data-catalog-state="ok"');
    expect(markup).not.toContain("<form");
    expect(markup).not.toContain("1 produkt");
    expect(markup).not.toContain("<ul");
  });

  it("is a 200 with the metadata of the category, without noindex", async () => {
    const metadata = await generateMetadata(metaProps(["bieganie", "buty"]));
    expect(metadata.title).toBe("Buty | Worf");
    expect(metadata.robots).toBeUndefined();
    expect(metadata.alternates).toEqual({ canonical: "http://store.test/c/bieganie/buty" });
  });
});

describe("the category page when the offers cannot be loaded now", () => {
  // docs/features/overload-protection/spec.md, R3: the products show without prices, as before, but the answer is
  // degraded for the measurements.
  it("shows the list and marks it degraded, not ok", async () => {
    vi.mocked(loadCatalog).mockResolvedValue({ ...okPage(), offers: {}, offersFailed: true });
    const markup = await html(["bieganie", "buty"]);
    expect(markup).toContain('data-catalog-state="degraded"');
    expect(markup).not.toContain('data-catalog-state="ok"');
    expect(markup).toContain("Produkt 1");
    expect(markup).not.toContain('data-catalog-state="unavailable"');
  });
});
