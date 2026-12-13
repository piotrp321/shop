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
  toggleBrand,
  toggleOption,
  toggleParameter,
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
      options: ["Kolor:czarne", "Rozmiar:42"], brands: [], parameters: [],
      category: "turystyka/biwak",
      page: "2",
    });
  });

  it("leaves out empty values (a form without JavaScript sends every field) and unknown parameters", () => {
    expect(readListingState({ sort: "", "cena-od": "", "cena-do": "", o: ["", "Kolor:czarne"], kategoria: "", utm_source: "x" }, "search")).toEqual({
      options: ["Kolor:czarne"], brands: [], parameters: [],
    });
  });

  it("does not read `q` and `page` of the query: the phrase and the page come from the path", () => {
    expect(readListingState({ q: "kurtka", page: "3" }, "search")).toEqual({ options: [], brands: [], parameters: [] });
    expect(readListingState({ q: "kurtka", page: "3" }, "list", { page: 3 })).toEqual({ options: [], brands: [], parameters: [], page: "3" });
  });

  it("has no page on the first page, and takes the phrase on a search only", () => {
    expect(readListingState({}, "search", { phrase: "kurtka", page: 1 })).toEqual({ options: [], brands: [], parameters: [], q: "kurtka" });
    expect(readListingState({}, "list", { phrase: "kurtka" })).toEqual({ options: [], brands: [], parameters: [] });
  });

  it("ignores the phrase and the category on a listing page, so they reach neither the API nor the addresses", () => {
    const state = readListingState({ kategoria: "bieganie", sort: "nazwa" }, "list", { phrase: "kurtka" });
    expect(state).toEqual({ sort: "nazwa", options: [], brands: [], parameters: [] });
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
  const state = (over: Partial<Parameters<typeof toApiQuery>[0]> = {}) => ({ options: [], brands: [], parameters: [], ...over });

  it("is empty for a state without parameters", () => {
    expect(toApiQuery(state())).toEqual({});
  });

  it("maps every parameter, whole zloty to grosze and the sort to the API name", () => {
    expect(
      toApiQuery(
        state({ q: "kurtka", sort: "cena-malejaco", priceFrom: "100", priceTo: "250", available: "1", options: ["Kolor:czarne", "Kolor:biały"], brands: [], parameters: [], page: "3" }),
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
        options: ["Kolor:czarne", "Rozmiar:42"], brands: [], parameters: [],
        category: "turystyka/biwak",
      }),
    ).toBe("/szukaj/kurtka%20zimowa?sort=cena-rosnaco&cena-od=100&cena-do=200&dostepne=1&o=Kolor%3Aczarne&o=Rozmiar%3A42&kategoria=turystyka%2Fbiwak");
  });

  it("is the bare path without parameters", () => {
    expect(listingHref("/", { options: [], brands: [], parameters: [] })).toBe("/");
    expect(listingHref("/bieganie/buty", { options: [], brands: [], parameters: [] })).toBe("/bieganie/buty");
  });

  it("puts the page in the path, not in the query", () => {
    expect(listingHref("/", { options: ["Kolor:czarne"], brands: [], parameters: [] }, { page: "5" })).toBe("/5?o=Kolor%3Aczarne");
    expect(listingHref("/bieganie", { options: [], brands: [], parameters: [] }, { page: "2" })).toBe("/bieganie/2");
    expect(listingHref("/szukaj/kurtka", { options: [], brands: [], parameters: [] }, { page: "2" })).toBe("/szukaj/kurtka/2");
  });

  it("removes the page on every change, unless the change sets it", () => {
    const state = { options: ["Kolor:czarne"], brands: [], parameters: [], page: "4" };
    expect(listingHref("/", state, { sort: "nazwa" })).toBe("/?sort=nazwa&o=Kolor%3Aczarne");
    expect(listingHref("/", state, { options: [], brands: [], parameters: [] })).toBe("/");
    expect(listingHref("/", state, { page: "5" })).toBe("/5?o=Kolor%3Aczarne");
  });

  it("encodes values that could break the address", () => {
    expect(listingHref("/szukaj/a%26b", { options: ["Kolor:x&y"], brands: [], parameters: [], category: "a&b#c" })).toBe("/szukaj/a%26b?o=Kolor%3Ax%26y&kategoria=a%26b%23c");
  });
});

describe("toggleOption, clearedFilters and the filter predicates", () => {
  it("adds a missing option and removes a present one, keeping the order of the others", () => {
    const state = { options: ["Kolor:czarne", "Rozmiar:42"], brands: [], parameters: [], page: "2" };
    expect(toggleOption(state, "Kolor:biały").options).toEqual(["Kolor:czarne", "Rozmiar:42", "Kolor:biały"]);
    expect(toggleOption(state, "Kolor:czarne").options).toEqual(["Rozmiar:42"]);
    expect(toggleOption(state, "Kolor:czarne").page).toBeUndefined();
  });

  it("clears the filters but keeps the phrase and the sort", () => {
    expect(
      clearedFilters({ q: "kurtka", sort: "cena-rosnaco", priceFrom: "1", priceTo: "2", available: "1", options: ["a:b"], brands: [], parameters: [], category: "x", page: "3" }),
    ).toEqual({ q: "kurtka", sort: "cena-rosnaco", options: [], brands: [], parameters: [] });
  });

  it("knows when filters are active (the sort and the phrase are not filters) and when the listing is refined (the sort is)", () => {
    expect(hasFilters({ options: [], brands: [], parameters: [] })).toBe(false);
    expect(hasFilters({ q: "x", sort: "nazwa", options: [], brands: [], parameters: [], page: "2" })).toBe(false);
    expect(hasFilters({ options: ["a:b"], brands: [], parameters: [] })).toBe(true);
    expect(hasFilters({ priceFrom: "1", options: [], brands: [], parameters: [] })).toBe(true);
    expect(hasFilters({ priceTo: "1", options: [], brands: [], parameters: [] })).toBe(true);
    expect(hasFilters({ available: "1", options: [], brands: [], parameters: [] })).toBe(true);
    expect(hasFilters({ category: "x", options: [], brands: [], parameters: [] })).toBe(true);
    expect(isRefined({ options: [], brands: [], parameters: [], page: "2" })).toBe(false);
    expect(isRefined({ q: "x", options: [], brands: [], parameters: [], category: "x" })).toBe(false);
    expect(isRefined({ sort: "nazwa", options: [], brands: [], parameters: [] })).toBe(true);
    expect(isRefined({ options: ["a:b"], brands: [], parameters: [] })).toBe(true);
    expect(isRefined({ available: "1", options: [], brands: [], parameters: [] })).toBe(true);
    expect(isRefined({ priceFrom: "1", options: [], brands: [], parameters: [] })).toBe(true);
    expect(isRefined({ priceTo: "1", options: [], brands: [], parameters: [] })).toBe(true);
  });

  it("sorts by relevance by default with a phrase and by name otherwise", () => {
    expect(defaultSort({ q: "kurtka", options: [], brands: [], parameters: [] })).toBe("trafnosc");
    expect(defaultSort({ options: [], brands: [], parameters: [] })).toBe("nazwa");
  });
});

describe("invalidFilterExit", () => {
  const BAD_PRICE = "Pokaż wyniki bez błędnej ceny";
  const NO_FILTERS = "Pokaż wyniki bez filtrów";

  it("drops only a price that is not whole zloty and keeps the other filters, the sort and the phrase", () => {
    expect(invalidFilterExit("/buty", { priceFrom: "99,50", priceTo: "200", sort: "nazwa", options: ["Kolor:czarne"], brands: [], parameters: [], page: "2" })).toEqual({
      href: "/buty?sort=nazwa&cena-do=200&o=Kolor%3Aczarne",
      label: BAD_PRICE,
    });
    expect(invalidFilterExit("/szukaj/kurtka", { q: "kurtka", priceFrom: "1", priceTo: "abc", options: [], brands: [], parameters: [], category: "bieganie" })).toEqual({
      href: "/szukaj/kurtka?cena-od=1&kategoria=bieganie",
      label: BAD_PRICE,
    });
    expect(invalidFilterExit("/", { priceFrom: "12.5", priceTo: "-3", options: ["Kolor:czarne"], brands: [], parameters: [] })).toEqual({ href: "/?o=Kolor%3Aczarne", label: BAD_PRICE });
  });

  it("drops all filters and the sort when the cause is not a malformed price, or not only one the store can tell", () => {
    expect(invalidFilterExit("/buty", { priceFrom: "300", priceTo: "100", options: ["Kolor:czarne"], brands: [], parameters: [] })).toEqual({ href: "/buty", label: NO_FILTERS });
    expect(invalidFilterExit("/buty", { priceFrom: "99,50", sort: "popularne", options: [], brands: [], parameters: [] })).toEqual({ href: "/buty", label: NO_FILTERS });
    expect(invalidFilterExit("/szukaj/kurtka%20zimowa", { q: "kurtka zimowa", available: "tak", category: "nie-ma", options: [], brands: [], parameters: [] })).toEqual({
      href: "/szukaj/kurtka%20zimowa",
      label: NO_FILTERS,
    });
  });

  it("has no link on the home page without a malformed price: „Zobacz cały katalog” is the way back", () => {
    expect(invalidFilterExit("/", { sort: "popularne", options: [], brands: [], parameters: [] })).toBeUndefined();
  });
});

describe("brands and parameters", () => {
  const NONE = { options: [], brands: [], parameters: [] };

  it("reads `marka` and `parametr` from the query, all the values of each", () => {
    expect(readListingState({ marka: ["Puls", "Żółw"], parametr: ["Materiał:len: 100%"] }, "list")).toEqual({
      options: [],
      brands: ["Puls", "Żółw"],
      parameters: ["Materiał:len: 100%"],
    });
  });

  it("sends them to the API as `brand` and `parameter`, after the options and in a fixed order whatever the order of the address", () => {
    const state = readListingState({ parametr: ["Materiał:bawełna"], marka: ["Puls"], o: ["Kolor:czarne"], "cena-od": "100" }, "list");
    const query = toApiQuery(state, "cat")!;
    expect(query).toEqual({ category: "cat", option: ["Kolor:czarne"], parameter: ["Materiał:bawełna"], brand: ["Puls"], priceMin: "10000" });
    expect(Object.keys(query)).toEqual(["category", "option", "parameter", "brand", "priceMin"]);
  });

  it("writes them into the address between the options and the category of a search, and a change drops the page", () => {
    const state = { ...NONE, q: "buty", options: ["Kolor:czarne"], brands: ["Żółw"], parameters: ["Materiał:len: 100%"], category: "bieganie", page: "3" };
    expect(listingHref("/szukaj/buty", state)).toBe(
      "/szukaj/buty?o=Kolor%3Aczarne&marka=%C5%BB%C3%B3%C5%82w&parametr=Materia%C5%82%3Alen%3A+100%25&kategoria=bieganie",
    );
  });

  it("round-trips through the address: what listingHref writes readListingState reads back", () => {
    const state = { ...NONE, brands: ["Żółć & Syn", "Puls"], parameters: ["Materiał:len: 100%", "Rozmiar:a=b"] };
    const query = Object.fromEntries([...new Set(new URL(listingHref("/", state), "http://x").searchParams.keys())].map((key) => [key, new URL(listingHref("/", state), "http://x").searchParams.getAll(key)]));
    expect(readListingState(query, "list")).toEqual(state);
  });

  it("toggles a brand and a parameter on and off, dropping the page", () => {
    const on = toggleParameter(toggleBrand({ ...NONE, page: "2" }, "Puls"), "Materiał:len");
    expect(on).toEqual({ options: [], brands: ["Puls"], parameters: ["Materiał:len"], page: undefined });
    expect(toggleBrand(on, "Puls").brands).toEqual([]);
    expect(toggleParameter(on, "Materiał:len").parameters).toEqual([]);
  });

  it("counts them as filters (cleared by „Wyczyść filtry”) and as a refinement of the listing (noindex)", () => {
    expect(hasFilters({ ...NONE, brands: ["Puls"] })).toBe(true);
    expect(hasFilters({ ...NONE, parameters: ["Materiał:len"] })).toBe(true);
    expect(isRefined({ ...NONE, brands: ["Puls"] })).toBe(true);
    expect(isRefined({ ...NONE, parameters: ["Materiał:len"] })).toBe(true);
    expect(clearedFilters({ ...NONE, q: "buty", brands: ["Puls"], parameters: ["Materiał:len"] })).toEqual({ ...NONE, q: "buty" });
  });
});
