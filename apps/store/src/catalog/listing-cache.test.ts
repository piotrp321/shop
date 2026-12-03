import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { TREE } from "./fixtures";
import { isCurrentCategoryAddress, LISTING_CACHE_PREFIX, LISTING_HTML_REVALIDATE_SECONDS, listingCachePath, readListingCacheQuery } from "./listing-cache";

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

  beforeEach(() => {
    reads = 0;
    requests.length = 0;
    tree = () => new Response(JSON.stringify(TREE), { headers: { "Content-Type": "application/json" } });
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
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    vi.unstubAllEnvs();
    vi.restoreAllMocks();
  });

  // Each test starts past the lifetime of whatever an earlier one read.
  let clock = 1_000_000;
  const later = () => (clock += 100_000);

  it("is cached only for a path of the current tree, matched slug by slug like the page", async () => {
    const now = later();
    expect(await isCurrentCategoryAddress("/c/bieganie", now)).toBe(true);
    expect(await isCurrentCategoryAddress("/c/bieganie/buty/trailowe", now)).toBe(true);
    expect(await isCurrentCategoryAddress("/c/rower/kaski", now)).toBe(true);
    // An old address (a redirect), an unknown one (404) and a slug in another case render on the request.
    for (const pathname of ["/c/bieganie/kaski", "/c/biegi", "/c/Bieganie", "/c/buty", "/c/bieganie/buty/trailowe/x", "/c/", "/szukaj"]) {
      expect(await isCurrentCategoryAddress(pathname, now)).toBe(false);
    }
    expect(reads).toBe(1);
  });

  it("reads the tree again after the lifetime of a listing entry, so a renamed category reaches its redirect", async () => {
    const now = later();
    expect(await isCurrentCategoryAddress("/c/rower", now)).toBe(true);
    tree = () => new Response(JSON.stringify(TREE.filter((category) => category.slug !== "rower")), { headers: { "Content-Type": "application/json" } });
    expect(await isCurrentCategoryAddress("/c/rower", now + LISTING_HTML_REVALIDATE_SECONDS * 1000 - 1)).toBe(true);
    expect(await isCurrentCategoryAddress("/c/rower", now + LISTING_HTML_REVALIDATE_SECONDS * 1000)).toBe(false);
    expect(reads).toBe(2);
  });

  it("renders every category address on the request for the same time when the tree cannot be read", async () => {
    const now = later();
    tree = () => new Response("unavailable", { status: 503 });
    expect(await isCurrentCategoryAddress("/c/bieganie", now)).toBe(false);
    tree = () => new Response(JSON.stringify(TREE), { headers: { "Content-Type": "application/json" } });
    expect(await isCurrentCategoryAddress("/c/bieganie", now + 1)).toBe(false);
    expect(await isCurrentCategoryAddress("/c/bieganie", now + LISTING_HTML_REVALIDATE_SECONDS * 1000)).toBe(true);
    expect(reads).toBe(2);
  });

  it("keeps the tree read out of the Next.js data cache", async () => {
    await isCurrentCategoryAddress("/c/bieganie", later());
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
