import { describe, expect, it } from "vitest";
import { EMPTY_FACETS, makeProduct, node } from "./fixtures";
import { buildCatalogMetadata, buildCategoryMetadata, buildSearchMetadata } from "./page-metadata";

const STORE = "http://store.test";
const page = (n: number, items = [makeProduct(1)]) => ({ items, page: n, perPage: 24, total: items.length, pageCount: 1, facets: EMPTY_FACETS });
const ok = (n = 1, items = [makeProduct(1)]) => ({ kind: "ok" as const, products: page(n, items), offers: {} });
// Buty at /bieganie/buty.
const BUTY = { ...node("buty", "Buty"), path: "bieganie/buty" };

describe("buildCatalogMetadata (the whole catalogue)", () => {
  it("describes the whole catalogue", () => {
    expect(buildCatalogMetadata(ok(), undefined, STORE, false)).toEqual({
      title: "Wszystkie produkty | Worf",
      description: "Wszystkie produkty w sklepie Worf.",
      alternates: { canonical: "http://store.test/" },
    });
  });

  it("adds the page to the title and makes /<n> the canonical address after page 1", () => {
    expect(buildCatalogMetadata(ok(3), 3, STORE, false)).toMatchObject({
      title: "Wszystkie produkty – strona 3 | Worf",
      alternates: { canonical: "http://store.test/3" },
    });
  });

  it("leaves page 1 out of the title and the canonical address", () => {
    expect(buildCatalogMetadata(ok(1), 1, STORE, false)).toMatchObject({
      title: "Wszystkie produkty | Worf",
      alternates: { canonical: "http://store.test/" },
    });
  });

  it("tolerates a trailing slash in the store address", () => {
    expect(buildCatalogMetadata(ok(), undefined, "http://store.test/", false).alternates?.canonical).toBe("http://store.test/");
    expect(buildCatalogMetadata(ok(2), 2, "http://store.test/", false).alternates?.canonical).toBe("http://store.test/2");
  });

  it("does not set robots for a normal page or an empty first page", () => {
    expect(buildCatalogMetadata(ok(), undefined, STORE, false)).not.toHaveProperty("robots");
    expect(buildCatalogMetadata(ok(2), 2, STORE, false)).not.toHaveProperty("robots");
    expect(buildCatalogMetadata(ok(1, []), undefined, STORE, false)).not.toHaveProperty("robots");
  });

  it("sets noindex for an invalid filter and keeps the invalid value out of the title", () => {
    const metadata = buildCatalogMetadata({ kind: "invalid-filter" }, undefined, STORE, false);
    expect(metadata).toMatchObject({
      title: "Nieprawidłowy filtr | Worf",
      robots: { index: false },
      alternates: { canonical: "http://store.test/" },
    });
    expect(metadata).not.toHaveProperty("description");
  });
});

describe("buildCategoryMetadata (a category page)", () => {
  it("names the category and makes its own address canonical", () => {
    expect(buildCategoryMetadata(ok(), BUTY, undefined, STORE, false)).toEqual({
      title: "Buty | Worf",
      description: "Produkty z kategorii Buty w sklepie Worf.",
      alternates: { canonical: "http://store.test/bieganie/buty" },
    });
  });

  it("leaves page 1 out of the canonical address and makes /<path>/<n> canonical after it", () => {
    expect(buildCategoryMetadata(ok(1), BUTY, 1, STORE, false)).toMatchObject({
      title: "Buty | Worf",
      alternates: { canonical: "http://store.test/bieganie/buty" },
    });
    expect(buildCategoryMetadata(ok(2), BUTY, 2, STORE, false)).toMatchObject({
      title: "Buty – strona 2 | Worf",
      alternates: { canonical: "http://store.test/bieganie/buty/2" },
    });
  });

  it("does not set robots for a normal page or an empty first page", () => {
    expect(buildCategoryMetadata(ok(), BUTY, undefined, STORE, false)).not.toHaveProperty("robots");
    expect(buildCategoryMetadata(ok(2), BUTY, 2, STORE, false)).not.toHaveProperty("robots");
    expect(buildCategoryMetadata(ok(1, []), BUTY, undefined, STORE, false)).not.toHaveProperty("robots");
  });

  it("sets noindex for an invalid filter and points the canonical address at the category", () => {
    const metadata = buildCategoryMetadata({ kind: "invalid-filter" }, BUTY, undefined, STORE, false);
    expect(metadata).toMatchObject({
      title: "Nieprawidłowy filtr | Worf",
      robots: { index: false },
      alternates: { canonical: "http://store.test/bieganie/buty" },
    });
    expect(metadata).not.toHaveProperty("description");
  });
});

describe("a refined listing (a sort or a filter in the address)", () => {
  const NOINDEX_FOLLOW = { index: false, follow: true };

  it("is noindex, follow with the plain catalogue address as canonical, without the page", () => {
    expect(buildCatalogMetadata(ok(3), 3, STORE, true)).toMatchObject({
      title: "Wszystkie produkty – strona 3 | Worf",
      robots: NOINDEX_FOLLOW,
      alternates: { canonical: "http://store.test/" },
    });
  });

  it("is noindex, follow with the category address as canonical, without the page", () => {
    expect(buildCategoryMetadata(ok(2), BUTY, 2, STORE, true)).toMatchObject({
      robots: NOINDEX_FOLLOW,
      alternates: { canonical: "http://store.test/bieganie/buty" },
    });
  });

  it("stays noindex, follow for an empty result", () => {
    expect(buildCategoryMetadata(ok(1, []), BUTY, undefined, STORE, true)).toMatchObject({ robots: NOINDEX_FOLLOW });
  });

  it("is noindex for an invalid filter, as before", () => {
    expect(buildCategoryMetadata({ kind: "invalid-filter" }, BUTY, undefined, STORE, true)).toMatchObject({
      title: "Nieprawidłowy filtr | Worf",
      robots: { index: false },
    });
  });
});

describe("buildSearchMetadata (/szukaj)", () => {
  it("titles the page with the phrase, is noindex, follow and has no canonical address", () => {
    const metadata = buildSearchMetadata(ok(), "kurtki");
    expect(metadata).toMatchObject({ title: "Wyniki dla „kurtki” | Worf", robots: { index: false, follow: true } });
    expect(metadata).not.toHaveProperty("alternates");
  });

  it("is noindex, follow also for an empty result and a later page", () => {
    expect(buildSearchMetadata(ok(1, []), "xyz")).toMatchObject({ robots: { index: false, follow: true } });
    expect(buildSearchMetadata(ok(2), "kurtki")).toMatchObject({ title: "Wyniki dla „kurtki” – strona 2 | Worf" });
  });

  it("has a title without a phrase when the phrase is too short to search", () => {
    const metadata = buildSearchMetadata({ kind: "short-phrase" }, undefined);
    expect(metadata).toMatchObject({ title: "Wyszukiwanie | Worf", robots: { index: false, follow: true } });
    expect(metadata).not.toHaveProperty("alternates");
  });

  it("is noindex for an invalid filter and keeps the phrase out of the title", () => {
    const metadata = buildSearchMetadata({ kind: "invalid-filter" }, "<script>");
    expect(metadata).toMatchObject({ title: "Nieprawidłowy filtr | Worf", robots: { index: false } });
    expect(metadata).not.toHaveProperty("alternates");
  });
});
