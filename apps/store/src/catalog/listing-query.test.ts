import { describe, expect, it } from "vitest";
import {
  clearedFilters,
  defaultSort,
  hasFilters,
  invalidFilterExit,
  isRefined,
  isShortPhrase,
  listingHref,
  normalizePhrase,
  readListingState,
  toApiQuery,
  toggleOption,
} from "./listing-query";

describe("readListingState", () => {
  it("reads the filters from the query (the first value of a repeated one, all values of `o`), the phrase and the page from the path", () => {
    expect(
      readListingState(
        { sort: ["cena-rosnaco", "nazwa"], "cena-od": "100", "cena-do": "200", dostepne: "1", o: ["Kolor:czarne", "Rozmiar:42"], kategoria: ["turystyka/biwak", "x"] },
        "search",
        { phrase: "kurtki", page: 2 },
      ),
    ).toEqual({
      q: "kurtki",
      sort: "cena-rosnaco",
      priceFrom: "100",
      priceTo: "200",
      available: "1",
      options: ["Kolor:czarne", "Rozmiar:42"],
      category: "turystyka/biwak",
      page: "2",
    });
  });

  it("leaves out empty values (a form without JavaScript sends every field) and unknown parameters", () => {
    expect(readListingState({ sort: "", "cena-od": "", "cena-do": "", o: ["", "Kolor:czarne"], kategoria: "", utm_source: "x" }, "search")).toEqual({
      options: ["Kolor:czarne"],
    });
  });

  it("does not read `q` and `page` of the query: the phrase and the page come from the path", () => {
    expect(readListingState({ q: "kurtka", page: "3" }, "search")).toEqual({ options: [] });
    expect(readListingState({ q: "kurtka", page: "3" }, "list", { page: 3 })).toEqual({ options: [], page: "3" });
  });

  it("has no page on the first page, and takes the phrase on a search only", () => {
    expect(readListingState({}, "search", { phrase: "kurtka", page: 1 })).toEqual({ options: [], q: "kurtka" });
    expect(readListingState({}, "list", { phrase: "kurtka" })).toEqual({ options: [] });
  });

  it("ignores the phrase and the category on a listing page, so they reach neither the API nor the addresses", () => {
    const state = readListingState({ kategoria: "bieganie", sort: "nazwa" }, "list", { phrase: "kurtka" });
    expect(state).toEqual({ sort: "nazwa", options: [] });
    expect(listingHref("/bieganie", state)).toBe("/bieganie?sort=nazwa");
  });
});

describe("normalizePhrase", () => {
  it("trims the phrase and cuts it to 100 characters", () => {
    expect(normalizePhrase("  kurtka  ")).toBe("kurtka");
    expect(normalizePhrase("   ")).toBe("");
    expect(normalizePhrase("a".repeat(150))).toBe("a".repeat(100));
    expect(normalizePhrase("ą".repeat(150))).toBe("ą".repeat(100));
  });

  it("trims NUL like the API does (PHP trim), so a phrase of one letter and NUL is short, not an invalid filter", () => {
    expect(normalizePhrase("\0kurtka\0 ")).toBe("kurtka");
    expect(normalizePhrase("\0")).toBe("");
    expect(normalizePhrase("a\0")).toBe(normalizePhrase("a "));
    expect(isShortPhrase(normalizePhrase("a\0"))).toBe(true);
  });

  it("trims in linear time, so a long run of spaces or NUL inside the phrase cannot block the server", () => {
    // A backtracking trim takes over a second here (quadratic in the run), a linear one a few milliseconds. A busy CI
    // runner can stall a single run past any tight limit, so the run is repeated up to three times and the fastest
    // one counts.
    for (const run of [" ".repeat(50_000), "\0".repeat(50_000), " \0".repeat(25_000)]) {
      let fastest = Infinity;
      for (let attempt = 0; attempt < 3 && fastest >= 250; attempt++) {
        const started = performance.now();
        expect(normalizePhrase(`${run}a${run}b${run}`)).toBe(`a${run}b`.slice(0, 100));
        fastest = Math.min(fastest, performance.now() - started);
      }
      expect(fastest).toBeLessThan(250);
    }
  });
});

describe("isShortPhrase", () => {
  it("is true below 2 characters, counted as characters, not bytes", () => {
    expect(isShortPhrase(undefined)).toBe(true);
    expect(isShortPhrase("a")).toBe(true);
    expect(isShortPhrase("ą")).toBe(true);
    expect(isShortPhrase("ab")).toBe(false);
    expect(isShortPhrase("ąć")).toBe(false);
  });
});

describe("toApiQuery", () => {
  const state = (over: Partial<Parameters<typeof toApiQuery>[0]> = {}) => ({ options: [], ...over });

  it("is empty for a state without parameters", () => {
    expect(toApiQuery(state())).toEqual({});
  });

  it("maps every parameter, whole zloty to grosze and the sort to the API name", () => {
    expect(
      toApiQuery(
        state({ q: "kurtka", sort: "cena-malejaco", priceFrom: "100", priceTo: "250", available: "1", options: ["Kolor:czarne", "Kolor:biały"], page: "3" }),
        "cat-id",
      ),
    ).toEqual({
      category: "cat-id",
      q: "kurtka",
      option: ["Kolor:czarne", "Kolor:biały"],
      priceMin: "10000",
      priceMax: "25000",
      available: true,
      sort: "price_desc",
      page: "3",
    });
  });

  it("adds 00 only to a value of digits; anything else goes unchanged, so the API answers 400", () => {
    expect(toApiQuery(state({ priceFrom: "0" }))?.priceMin).toBe("000");
    expect(toApiQuery(state({ priceFrom: "007" }))?.priceMin).toBe("00700");
    for (const value of ["12.5", "12,5", "-3", "abc", " 10", "1e3", "１２", "10 zł"]) {
      expect(toApiQuery(state({ priceFrom: value, priceTo: value }))).toMatchObject({ priceMin: value, priceMax: value });
    }
  });

  it("is null (an invalid filter, no call to the API) for an unknown sort or a dostepne other than 1", () => {
    expect(toApiQuery(state({ sort: "popularne" }))).toBeNull();
    expect(toApiQuery(state({ sort: "price_asc" }))).toBeNull();
    expect(toApiQuery(state({ available: "0" }))).toBeNull();
    expect(toApiQuery(state({ available: "true" }))).toBeNull();
  });

});

describe("listingHref", () => {
  it("writes the filters in a fixed order with the URL names, and leaves the phrase to the path", () => {
    expect(
      listingHref("/szukaj/kurtka%20zimowa", {
        q: "kurtka zimowa",
        sort: "cena-rosnaco",
        priceFrom: "100",
        priceTo: "200",
        available: "1",
        options: ["Kolor:czarne", "Rozmiar:42"],
        category: "turystyka/biwak",
      }),
    ).toBe("/szukaj/kurtka%20zimowa?sort=cena-rosnaco&cena-od=100&cena-do=200&dostepne=1&o=Kolor%3Aczarne&o=Rozmiar%3A42&kategoria=turystyka%2Fbiwak");
  });

  it("is the bare path without parameters", () => {
    expect(listingHref("/", { options: [] })).toBe("/");
    expect(listingHref("/bieganie/buty", { options: [] })).toBe("/bieganie/buty");
  });

  it("puts the page in the path, not in the query", () => {
    expect(listingHref("/", { options: ["Kolor:czarne"] }, { page: "5" })).toBe("/5?o=Kolor%3Aczarne");
    expect(listingHref("/bieganie", { options: [] }, { page: "2" })).toBe("/bieganie/2");
    expect(listingHref("/szukaj/kurtka", { options: [] }, { page: "2" })).toBe("/szukaj/kurtka/2");
  });

  it("removes the page on every change, unless the change sets it", () => {
    const state = { options: ["Kolor:czarne"], page: "4" };
    expect(listingHref("/", state, { sort: "nazwa" })).toBe("/?sort=nazwa&o=Kolor%3Aczarne");
    expect(listingHref("/", state, { options: [] })).toBe("/");
    expect(listingHref("/", state, { page: "5" })).toBe("/5?o=Kolor%3Aczarne");
  });

  it("encodes values that could break the address", () => {
    expect(listingHref("/szukaj/a%26b", { options: ["Kolor:x&y"], category: "a&b#c" })).toBe("/szukaj/a%26b?o=Kolor%3Ax%26y&kategoria=a%26b%23c");
  });
});

describe("toggleOption, clearedFilters and the filter predicates", () => {
  it("adds a missing option and removes a present one, keeping the order of the others", () => {
    const state = { options: ["Kolor:czarne", "Rozmiar:42"], page: "2" };
    expect(toggleOption(state, "Kolor:biały").options).toEqual(["Kolor:czarne", "Rozmiar:42", "Kolor:biały"]);
    expect(toggleOption(state, "Kolor:czarne").options).toEqual(["Rozmiar:42"]);
    expect(toggleOption(state, "Kolor:czarne").page).toBeUndefined();
  });

  it("clears the filters but keeps the phrase and the sort", () => {
    expect(
      clearedFilters({ q: "kurtka", sort: "cena-rosnaco", priceFrom: "1", priceTo: "2", available: "1", options: ["a:b"], category: "x", page: "3" }),
    ).toEqual({ q: "kurtka", sort: "cena-rosnaco", options: [] });
  });

  it("knows when filters are active (the sort and the phrase are not filters) and when the listing is refined (the sort is)", () => {
    expect(hasFilters({ options: [] })).toBe(false);
    expect(hasFilters({ q: "x", sort: "nazwa", options: [], page: "2" })).toBe(false);
    expect(hasFilters({ options: ["a:b"] })).toBe(true);
    expect(hasFilters({ priceFrom: "1", options: [] })).toBe(true);
    expect(hasFilters({ priceTo: "1", options: [] })).toBe(true);
    expect(hasFilters({ available: "1", options: [] })).toBe(true);
    expect(hasFilters({ category: "x", options: [] })).toBe(true);
    expect(isRefined({ options: [], page: "2" })).toBe(false);
    expect(isRefined({ q: "x", options: [], category: "x" })).toBe(false);
    expect(isRefined({ sort: "nazwa", options: [] })).toBe(true);
    expect(isRefined({ options: ["a:b"] })).toBe(true);
    expect(isRefined({ available: "1", options: [] })).toBe(true);
    expect(isRefined({ priceFrom: "1", options: [] })).toBe(true);
    expect(isRefined({ priceTo: "1", options: [] })).toBe(true);
  });

  it("sorts by relevance by default with a phrase and by name otherwise", () => {
    expect(defaultSort({ q: "kurtka", options: [] })).toBe("trafnosc");
    expect(defaultSort({ options: [] })).toBe("nazwa");
  });
});

describe("invalidFilterExit", () => {
  const BAD_PRICE = "Pokaż wyniki bez błędnej ceny";
  const NO_FILTERS = "Pokaż wyniki bez filtrów";

  it("drops only a price that is not whole zloty and keeps the other filters, the sort and the phrase", () => {
    expect(invalidFilterExit("/buty", { priceFrom: "99,50", priceTo: "200", sort: "nazwa", options: ["Kolor:czarne"], page: "2" })).toEqual({
      href: "/buty?sort=nazwa&cena-do=200&o=Kolor%3Aczarne",
      label: BAD_PRICE,
    });
    expect(invalidFilterExit("/szukaj/kurtka", { q: "kurtka", priceFrom: "1", priceTo: "abc", options: [], category: "bieganie" })).toEqual({
      href: "/szukaj/kurtka?cena-od=1&kategoria=bieganie",
      label: BAD_PRICE,
    });
    expect(invalidFilterExit("/", { priceFrom: "12.5", priceTo: "-3", options: ["Kolor:czarne"] })).toEqual({ href: "/?o=Kolor%3Aczarne", label: BAD_PRICE });
  });

  it("drops all filters and the sort when the cause is not a malformed price, or not only one the store can tell", () => {
    expect(invalidFilterExit("/buty", { priceFrom: "300", priceTo: "100", options: ["Kolor:czarne"] })).toEqual({ href: "/buty", label: NO_FILTERS });
    expect(invalidFilterExit("/buty", { priceFrom: "99,50", sort: "popularne", options: [] })).toEqual({ href: "/buty", label: NO_FILTERS });
    expect(invalidFilterExit("/szukaj/kurtka%20zimowa", { q: "kurtka zimowa", available: "tak", category: "nie-ma", options: [] })).toEqual({
      href: "/szukaj/kurtka%20zimowa",
      label: NO_FILTERS,
    });
  });

  it("has no link on the home page without a malformed price: „Zobacz cały katalog” is the way back", () => {
    expect(invalidFilterExit("/", { sort: "popularne", options: [] })).toBeUndefined();
  });
});
