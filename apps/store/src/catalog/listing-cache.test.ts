import { describe, expect, it } from "vitest";
import { LISTING_CACHE_PREFIX, LISTING_HTML_REVALIDATE_SECONDS, listingCachePath, readListingCacheQuery } from "./listing-cache";

const pathOf = (pathname: string, search = "") => listingCachePath(pathname, new URLSearchParams(search));

/** The query the internal route gives the page back, from the path the proxy made of an address. */
function roundTrip(pathname: string, search: string) {
  const path = pathOf(pathname, search);
  expect(path).not.toBeNull();
  const segment = path!.slice(LISTING_CACHE_PREFIX.length + 1).split("/")[0]!;
  return readListingCacheQuery(segment);
}

describe("the path of a listing in the HTML cache", () => {
  it("is the internal route of each listing, with the rest of the path of a category kept", () => {
    expect(pathOf("/")).toMatch(/^\/listing-cache\/[^/]+$/);
    expect(pathOf("/c/bieganie/buty")).toMatch(/^\/listing-cache\/[^/]+\/c\/bieganie\/buty$/);
    expect(pathOf("/szukaj", "q=kurtki")).toMatch(/^\/listing-cache\/[^/]+\/szukaj$/);
  });

  it("is none for any other address, which renders as it did", () => {
    for (const pathname of ["/c", "/c/", "/p/buty", "/cart", "/szukaj/kurtki", "/szukajka", "/cx/bieganie", "/listing-cache", "/api/menu"]) {
      expect(pathOf(pathname, "q=kurtki")).toBeNull();
    }
  });

  // Filter correctness: every parameter of the address reaches the page, so two addresses that may render differently
  // never share an entry.
  it("gives the page every parameter of the address back, repeated ones, Polish letters, spaces and empty values too", () => {
    expect(roundTrip("/szukaj", "q=%C5%BC%C3%B3%C5%82te+buty&o=Kolor%3Aczarne&o=Rozmiar%3A42&cena-od=100&dostepne=1&sort=cena-rosnaco&page=2&kategoria=bieganie%2Fbuty&utm_source=x&empty=")).toEqual({
      q: "żółte buty",
      o: ["Kolor:czarne", "Rozmiar:42"],
      "cena-od": "100",
      dostepne: "1",
      sort: "cena-rosnaco",
      page: "2",
      kategoria: "bieganie/buty",
      utm_source: "x",
      empty: "",
    });
    expect(roundTrip("/", "")).toEqual({});
    expect(roundTrip("/", "category=buty&page=3")).toEqual({ category: "buty", page: "3" });
  });

  it("differs when any parameter differs", () => {
    const paths = [
      pathOf("/c/bieganie"),
      pathOf("/c/bieganie", "page=2"),
      pathOf("/c/bieganie", "page=3"),
      pathOf("/c/bieganie", "sort=nazwa"),
      pathOf("/c/bieganie", "o=Kolor%3Aczarne"),
      pathOf("/c/bieganie", "o=Kolor%3Aczarne&o=Rozmiar%3A42"),
      pathOf("/c/bieganie", "o=Rozmiar%3A42&o=Kolor%3Aczarne"),
      pathOf("/c/bieganie", "dostepne=1"),
      pathOf("/c/bieganie", "cena-od=100"),
      pathOf("/c/bieganie", "cena-do=100"),
      pathOf("/c/bieganie/buty"),
      pathOf("/"),
      pathOf("/", "page=2"),
      pathOf("/szukaj", "q=buty"),
      pathOf("/szukaj", "q=Buty"),
      pathOf("/szukaj", "q=buty&kategoria=bieganie"),
    ];
    expect(new Set(paths).size).toBe(paths.length);
  });

  it("is the same for the same parameters in another order, and without the router's _rsc", () => {
    expect(pathOf("/szukaj", "sort=nazwa&q=buty&o=a&page=2&o=b")).toBe(pathOf("/szukaj", "q=buty&o=a&o=b&page=2&sort=nazwa"));
    expect(pathOf("/c/bieganie", "page=2&_rsc=1x2y3")).toBe(pathOf("/c/bieganie", "page=2"));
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
