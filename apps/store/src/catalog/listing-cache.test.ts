import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { TREE } from "./fixtures";
import { type currentCategoryId, type isCurrentCategoryAddress, LISTING_CACHE_PREFIX, LISTING_HTML_REVALIDATE_SECONDS, listingCachePath, readListingCacheQuery } from "./listing-cache";

const pathOf = (pathname: string, search = "") => listingCachePath(pathname, new URLSearchParams(search));

/** The query the internal route gives the page back, from the path the proxy made of an address. */
function roundTrip(pathname: string, search: string) {
  const path = pathOf(pathname, search);
  expect(path).not.toBeNull();
  const segment = path!.slice(LISTING_CACHE_PREFIX.length + 1).split("/")[0]!;
  return readListingCacheQuery(segment);
}

describe("the path of a listing in the HTML cache", () => {
  it("is the internal route of the home page, of the search and of a category", () => {
    expect(pathOf("/")).toMatch(/^\/listing-cache\/[^/]+$/);
    expect(pathOf("/szukaj", "q=kurtki")).toMatch(/^\/listing-cache\/[^/]+\/szukaj$/);
    expect(pathOf("/c/bieganie/buty", "page=2")).toMatch(/^\/listing-cache\/[^/]+\/c\/bieganie\/buty$/);
  });

  it("is none for any other address, which renders as it did", () => {
    for (const pathname of ["/c", "/c/", "/c//buty", "/c/bieganie/", "/p/buty", "/cart", "/szukaj/kurtki", "/szukajka", "/cx/bieganie", "/listing-cache", "/api/menu"]) {
      expect(pathOf(pathname, "q=kurtki")).toBeNull();
    }
  });

  // Filter correctness: every parameter of the address reaches the page, so two addresses that may render differently
  // never share an entry.
  it("gives the page every parameter of the address back, repeated ones, Polish letters, spaces and empty values too", () => {
    expect(roundTrip("/szukaj", "q=%C5%BC%C3%B3%C5%82te+buty&o=Kolor%3Aczarne&o=Rozmiar%3A42&cena-od=100&dostepne=1&sort=cena-rosnaco&page=2&kategoria=bieganie%2Fbuty&cena-do=")).toEqual({
      q: "żółte buty",
      o: ["Kolor:czarne", "Rozmiar:42"],
      "cena-od": "100",
      dostepne: "1",
      sort: "cena-rosnaco",
      page: "2",
      kategoria: "bieganie/buty",
      "cena-do": "",
    });
    expect(roundTrip("/", "")).toEqual({});
    expect(roundTrip("/", "sort=nazwa&page=3")).toEqual({ sort: "nazwa", page: "3" });
  });

  it("differs when any parameter differs", () => {
    const paths = [
      pathOf("/"),
      pathOf("/", "page=2"),
      pathOf("/", "page=3"),
      pathOf("/", "sort=nazwa"),
      pathOf("/", "o=Kolor%3Aczarne"),
      pathOf("/", "o=Kolor%3Aczarne&o=Rozmiar%3A42"),
      pathOf("/", "o=Rozmiar%3A42&o=Kolor%3Aczarne"),
      pathOf("/", "dostepne=1"),
      pathOf("/", "cena-od=100"),
      pathOf("/", "cena-do=100"),
      pathOf("/", "sort=najnowsze"),
      pathOf("/szukaj", "q=buty&kategoria=bieganie%2Fbuty"),
      pathOf("/szukaj", "q=buty"),
      pathOf("/szukaj", "q=Buty"),
      pathOf("/szukaj", "q=buty&kategoria=bieganie"),
      pathOf("/c/bieganie"),
      pathOf("/c/bieganie", "page=2"),
      pathOf("/c/bieganie/buty"),
      pathOf("/c/Bieganie"),
    ];
    expect(new Set(paths).size).toBe(paths.length);
  });

  it("is none for a listing with a parameter the page does not read, which renders on the request as before", () => {
    for (const search of ["utm_source=x", "page=2&gclid=abc", "q=buty&x=1", "empty=", "category=buty"]) {
      expect(pathOf("/szukaj", search)).toBeNull();
      expect(pathOf("/", search)).toBeNull();
      expect(pathOf("/c/bieganie", search)).toBeNull();
    }
    // A list ignores the phrase and its category: each value would be another entry of the same HTML.
    for (const search of ["q=buty", "kategoria=bieganie", "page=2&q=x"]) {
      expect(pathOf("/", search)).toBeNull();
      expect(pathOf("/c/bieganie", search)).toBeNull();
      expect(pathOf("/szukaj", search)).not.toBeNull();
    }
    expect(pathOf("/", "page=2&_rsc=1x2y3")).not.toBeNull();
  });

  it("is the same for the same parameters in another order, and without the router's _rsc", () => {
    expect(pathOf("/szukaj", "sort=nazwa&q=buty&o=a&page=2&o=b")).toBe(pathOf("/szukaj", "q=buty&o=a&o=b&page=2&sort=nazwa"));
    expect(pathOf("/", "page=2&_rsc=1x2y3")).toBe(pathOf("/", "page=2"));
  });
});

describe("a category address in the HTML cache", () => {
  let reads: number;
  let tree: () => Response;
  const requests: Request[] = [];
  // A fresh module per test: the paths of the tree live in it.
  let isCurrent: typeof isCurrentCategoryAddress;
  let categoryId: typeof currentCategoryId;
  const treeOf = (categories: typeof TREE) => () => new Response(JSON.stringify(categories), { headers: { "Content-Type": "application/json" } });
  const settled = () => new Promise((resolve) => setTimeout(resolve, 0));
  const LIFETIME = LISTING_HTML_REVALIDATE_SECONDS * 1000;

  beforeEach(async () => {
    reads = 0;
    requests.length = 0;
    tree = treeOf(TREE);
    vi.stubEnv("API_CATALOG_URL", "http://catalog.test");
    vi.stubGlobal(
      "fetch",
      vi.fn(async (request: Request) => {
        reads += 1;
        requests.push(request);
        return tree();
      }),
    );
    vi.spyOn(console, "error").mockImplementation(() => {});
    vi.resetModules();
    ({ isCurrentCategoryAddress: isCurrent, currentCategoryId: categoryId } = await import("./listing-cache"));
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    vi.unstubAllEnvs();
    vi.restoreAllMocks();
  });

  it("is cached only for a path of the current tree, matched slug by slug like the page", async () => {
    expect(await isCurrent("/c/bieganie", 0)).toBe(true);
    expect(await isCurrent("/c/bieganie/buty/trailowe", 0)).toBe(true);
    expect(await isCurrent("/c/rower/kaski", 0)).toBe(true);
    // An old address (a redirect), an unknown one (404) and a slug in another case render on the request.
    for (const pathname of ["/c/bieganie/kaski", "/c/biegi", "/c/Bieganie", "/c/buty", "/c/bieganie/buty/trailowe/x", "/c/", "/szukaj"]) {
      expect(await isCurrent(pathname, 0)).toBe(false);
    }
    expect(reads).toBe(1);
  });

  it("gives the id of the category of the path, from any depth of the tree, and null for an address that is not current", async () => {
    expect(await categoryId("/c/bieganie", 0)).toBe("bieganie");
    expect(await categoryId("/c/bieganie/buty/trailowe", 0)).toBe("trailowe");
    expect(await categoryId("/c/bieganie/kaski", 0)).toBeNull();
    expect(await categoryId("/szukaj", 0)).toBeNull();
  });

  it("reads the tree once for the requests that come before the first read ends", async () => {
    expect(await Promise.all([isCurrent("/c/bieganie", 0), isCurrent("/c/rower", 0), isCurrent("/c/biegi", 0)])).toEqual([true, true, false]);
    expect(reads).toBe(1);
  });

  it("reads the tree again after the lifetime of a listing entry, so a renamed category reaches its redirect", async () => {
    expect(await isCurrent("/c/rower", 0)).toBe(true);
    tree = treeOf(TREE.filter((category) => category.slug !== "rower"));
    expect(await isCurrent("/c/rower", LIFETIME - 1)).toBe(true);
    // The request that starts the next read, and those during it, answer from the last tree instead of waiting for the API.
    expect(await isCurrent("/c/rower", LIFETIME)).toBe(true);
    await settled();
    expect(await isCurrent("/c/rower", LIFETIME + 1)).toBe(false);
    expect(reads).toBe(2);
  });

  it("renders every category address on the request for the same time when the tree cannot be read", async () => {
    tree = () => new Response("unavailable", { status: 503 });
    expect(await isCurrent("/c/bieganie", 0)).toBe(false);
    tree = treeOf(TREE);
    expect(await isCurrent("/c/bieganie", LIFETIME - 1)).toBe(false);
    await isCurrent("/c/bieganie", LIFETIME);
    await settled();
    expect(await isCurrent("/c/bieganie", LIFETIME + 1)).toBe(true);
    expect(reads).toBe(2);
  });

  it("drops the last tree when a later read fails", async () => {
    expect(await isCurrent("/c/bieganie", 0)).toBe(true);
    tree = () => new Response("unavailable", { status: 503 });
    await isCurrent("/c/bieganie", LIFETIME);
    await settled();
    expect(await isCurrent("/c/bieganie", LIFETIME + 1)).toBe(false);
  });

  it("keeps the tree read out of the Next.js data cache", async () => {
    await isCurrent("/c/bieganie", 0);
    const request = requests[0]!;
    expect(new URL(request.url).href).toBe("http://catalog.test/api/v1/categories");
    expect(request.cache).toBe("no-store");
  });
});

describe("the lifetime of an entry", () => {
  // The handler (cache-handler.mjs, @fortedigital/nextjs-cache-handler) removes an entry at 1.5 × revalidate; until
  // then a stale entry is served while it renders again. W16: a change of a price or a stock is visible in p95 10 s,
  // so the age of the HTML leaves most of that to the events and Varnish purge before it.
  it("keeps the HTML of a listing at most 6 s", () => {
    expect(LISTING_HTML_REVALIDATE_SECONDS * 1.5).toBeLessThanOrEqual(6);
    expect(LISTING_HTML_REVALIDATE_SECONDS).toBeGreaterThan(0);
  });
});
