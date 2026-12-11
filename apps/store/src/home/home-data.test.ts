import { beforeEach, describe, expect, it, vi } from "vitest";

vi.mock("@/catalog/load-catalog", () => ({ loadCatalogForRequest: vi.fn(), loadOffersOf: vi.fn() }));
vi.mock("@/content/load-content", () => ({ loadHomeContentForRequest: vi.fn() }));

import { EMPTY_FACETS, makeOffer, makeProduct, node } from "@/catalog/fixtures";
import { loadCatalogForRequest as loadCatalog, loadOffersOf } from "@/catalog/load-catalog";
import { makeBanner, makeSection } from "@/content/fixtures";
import { loadHomeContentForRequest as loadContent } from "@/content/load-content";
import { loadHomeIntro, slidesOf } from "./home-data";

const TREE = [node("bieganie", "Bieganie", [node("buty", "Buty")]), node("turystyka", "Turystyka", [node("biwak", "Biwak")])];
const okPage = (n: number) => ({ kind: "ok" as const, products: { items: [makeProduct(n)], page: 1, perPage: 8, total: 1, pageCount: 1, facets: EMPTY_FACETS }, offers: { [makeProduct(n).id]: makeOffer(n) } });
const EMPTY = { kind: "ok" as const, products: { items: [], page: 1, perPage: 8, total: 0, pageCount: 0, facets: EMPTY_FACETS }, offers: {} };

beforeEach(() => {
  vi.mocked(loadCatalog).mockReset().mockResolvedValue(okPage(1));
  vi.mocked(loadContent).mockReset();
  vi.mocked(loadOffersOf).mockReset();
});

describe("slidesOf", () => {
  it("maps the banners in order, with the link only when the banner has the path and the label", () => {
    const slides = slidesOf([makeBanner(1), makeBanner(2, { linkPath: null, linkLabel: null })]);
    expect(slides.map((slide) => [slide.title, slide.link])).toEqual([
      ["Baner 1", { href: "/baner-1", label: "Zobacz 1" }],
      ["Baner 2", null],
    ]);
  });

  it("leaves out a banner whose photo has no WebP variant", () => {
    const withoutPhoto = makeBanner(2, { image: { ...makeBanner(2).image, variants: {} } });
    expect(slidesOf([makeBanner(1), withoutPhoto]).map((slide) => slide.title)).toEqual(["Baner 1"]);
  });
});

describe("loadHomeIntro", () => {
  it("reads the newest products for a section `new` and the products of the category for a `category` one, 8 per section", async () => {
    vi.mocked(loadContent).mockResolvedValue({
      banners: [],
      sections: [makeSection(1, "new", { title: "Nowości" }), makeSection(2, "category", { title: "Na biwak", categoryId: "biwak" })],
      featuredCategoryIds: [],
    });
    const intro = await loadHomeIntro(TREE);
    expect(vi.mocked(loadCatalog).mock.calls).toEqual([[{ sort: "newest", perPage: 8 }], [{ category: "biwak", perPage: 8 }]]);
    expect(intro.sections.map((section) => [section.title, section.href])).toEqual([
      ["Nowości", "/?sort=najnowsze"],
      ["Na biwak", "/turystyka/biwak"],
    ]);
  });

  it("leaves out a section without products, one of a category that is not in the tree and one without a category", async () => {
    vi.mocked(loadCatalog).mockResolvedValueOnce(EMPTY);
    vi.mocked(loadContent).mockResolvedValue({
      banners: [],
      sections: [
        makeSection(1, "new"),
        makeSection(2, "category", { categoryId: "nie-ma" }),
        makeSection(3, "category", { categoryId: null }),
        makeSection(5, "category", { title: "Buty", categoryId: "buty" }),
      ],
      featuredCategoryIds: [],
    });
    const intro = await loadHomeIntro(TREE);
    expect(intro.sections.map((section) => section.title)).toEqual(["Buty"]);
    expect(loadCatalog).toHaveBeenCalledTimes(2);
  });

  it("shows the promotions from the products of the content, with their offers in one request and no link, and leaves out an empty one", async () => {
    vi.mocked(loadOffersOf).mockResolvedValue({ [makeProduct(3).id]: makeOffer(3), [makeProduct(4).id]: makeOffer(4) });
    vi.mocked(loadContent).mockResolvedValue({
      banners: [],
      sections: [
        makeSection(1, "promotions", { title: "Promocje", products: [makeProduct(3), makeProduct(4)] }),
        makeSection(2, "promotions", { title: "Pusta", products: [] }),
        makeSection(3, "promotions", { title: "Bez pola", products: null }),
      ],
      featuredCategoryIds: [],
    });
    const intro = await loadHomeIntro(TREE);
    expect(intro.sections.map((section) => [section.title, section.href, section.products.length, Object.keys(section.offers).length])).toEqual([["Promocje", null, 2, 2]]);
    expect(loadOffersOf).toHaveBeenCalledTimes(1);
    expect(loadCatalog).not.toHaveBeenCalled();
  });

  it("gives the departments of the featured categories that the tree has, the banners as slides and nothing else without content", async () => {
    vi.mocked(loadContent).mockResolvedValue({ banners: [makeBanner(1)], sections: [], featuredCategoryIds: ["turystyka", "nie-ma"] });
    const intro = await loadHomeIntro(TREE);
    expect(intro.departments.map((department) => department.name)).toEqual(["Turystyka"]);
    expect(intro.slides).toHaveLength(1);
    expect(loadCatalog).not.toHaveBeenCalled();
  });

  it("fails when a read of the products fails (the page is not kept without its section)", async () => {
    vi.mocked(loadContent).mockResolvedValue({ banners: [], sections: [makeSection(1, "new")], featuredCategoryIds: [] });
    vi.mocked(loadCatalog).mockRejectedValue(new Error("catalog unavailable"));
    await expect(loadHomeIntro(TREE)).rejects.toThrow("catalog unavailable");
  });
});
