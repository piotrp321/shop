import type { components } from "@/api/schema";
import { appendFilterParams, categoryHref, readFilterParams, repeated, searchHref, withPage } from "./catalog-href";

type ProductSort = NonNullable<
  NonNullable<import("@/api/schema").operations["listProducts"]["parameters"]["query"]>["sort"]
>;

export type SearchParams = Record<string, string | string[] | undefined>;

/** `list` is `/` and `/<category path>`, `search` is `/szukaj/<phrase>`. */
export type ListingMode = "list" | "search";

/**
 * The parameters of a listing as they stand in the URL, with the URL's own names and values (whole zloty, URL sort
 * names). Nothing is validated here except what the shape needs; the API judges the values.
 */
export type ListingState = {
  /** The phrase of the path of `/szukaj/<phrase>`, normalized (`normalizePhrase`). Only on a search. */
  q?: string;
  sort?: string;
  /** `cena-od`, whole zloty as typed. */
  priceFrom?: string;
  /** `cena-do`, whole zloty as typed. */
  priceTo?: string;
  /** `dostepne` (`1` when valid). */
  available?: string;
  /** `o`, repeated: `<axis>:<value>`. */
  options: string[];
  /** `marka`, repeated: the brand as it is. */
  brands: string[];
  /** `parametr`, repeated: `<name>:<value>` (`splitParameterToken`). */
  parameters: string[];
  /** `kategoria`: the slug path of a category. Only on a search. */
  category?: string;
  /** The page of the path (`/<listing>/<n>`), from 2; absent on the first page. */
  page?: string;
};

/** The query of `GET /api/v1/products`. Numbers stay strings: the API judges them, the client only forwards them. */
export type ApiListQuery = {
  category?: string;
  q?: string;
  option?: string[];
  parameter?: string[];
  brand?: string[];
  priceMin?: string;
  priceMax?: string;
  available?: true;
  sort?: ProductSort;
  page?: string;
  /** Only the sections of the home page set it; the listings use the default size of the API. */
  perPage?: number;
};

export type ProductFacets = components["schemas"]["ProductFacets"];

const MAX_PHRASE = 100;
const MIN_PHRASE = 2;

const SORTS: Record<string, ProductSort> = {
  trafnosc: "relevance",
  nazwa: "name",
  "cena-rosnaco": "price_asc",
  "cena-malejaco": "price_desc",
  najnowsze: "newest",
};

// A repeated parameter (?page=1&page=2) counts as its first value; an empty one as absent (a form sends every field).
function first(value: string | string[] | undefined): string | undefined {
  const one = Array.isArray(value) ? value[0] : value;
  return one === undefined || one === "" ? undefined : one;
}

// The front trims the white space and NUL from the ends of the phrase before it counts the characters. The API trims by
// the rule of texts (white space, separators and the invisible characters U+200B, U+2060, U+FEFF and U+00AD) and
// refuses NUL and other control characters, so the count of the front and of the API can differ for a phrase with such
// characters at its ends. One walk from each end, so linear: a regex trim backtracks quadratically over a long run of
// spaces inside the phrase.
const isTrimmed = (char: string) => char === "\0" || /\s/.test(char);

function trimPhrase(phrase: string | undefined): string | undefined {
  if (phrase === undefined) return undefined;
  let start = 0;
  let end = phrase.length;
  while (start < end && isTrimmed(phrase[start])) start++;
  while (end > start && isTrimmed(phrase[end - 1])) end--;
  return phrase.slice(start, end);
}

/**
 * The phrase of a search as the store searches it and writes it in the address: without white space and NUL at the
 * ends, at most 100 characters. An address whose phrase is not in this form is redirected to the one that is.
 */
export function normalizePhrase(phrase: string): string {
  return [...(trimPhrase(phrase) ?? "")].slice(0, MAX_PHRASE).join("");
}

/**
 * The state of a listing: the filters and the sort from the query, the page and the phrase from the path (the route
 * gives them already checked). The query's own `page` and `q` are not read: they are not parameters of a listing.
 */
export function readListingState(query: SearchParams, mode: ListingMode, path: { phrase?: string; page?: number } = {}): ListingState {
  const state: ListingState = { options: repeated(query.o), ...readFilterParams(query) };
  const sort = first(query.sort);
  const priceFrom = first(query["cena-od"]);
  const priceTo = first(query["cena-do"]);
  const available = first(query.dostepne);
  if (sort !== undefined) state.sort = sort;
  if (priceFrom !== undefined) state.priceFrom = priceFrom;
  if (priceTo !== undefined) state.priceTo = priceTo;
  if (available !== undefined) state.available = available;
  if (path.page !== undefined && path.page > 1) state.page = String(path.page);
  if (mode === "search") {
    if (path.phrase) state.q = path.phrase;
    const category = first(query.kategoria);
    if (category !== undefined) state.category = category;
  }
  return state;
}

/** A phrase of fewer than 2 characters (or none) is not searched; the page says so without asking for products. */
export function isShortPhrase(phrase: string | undefined): boolean {
  return phrase === undefined || [...phrase].length < MIN_PHRASE;
}

const isWholeZloty = (zloty: string) => /^\d+$/.test(zloty);

/** The only thing the front does with a number: whole zloty to grosze. Anything but digits goes on unchanged. */
function toGrosze(zloty: string | undefined): string | undefined {
  return zloty !== undefined && isWholeZloty(zloty) ? `${zloty}00` : zloty;
}

/**
 * The state as the query of the API; `categoryId` is the category the page resolved. `null` means the state holds a
 * value the URL does not allow (an unknown sort, a `dostepne` other than 1): an invalid filter, no call to the API.
 * The keys come in a fixed order, which the per-request cache key relies on.
 */
export function toApiQuery(state: ListingState, categoryId?: string): ApiListQuery | null {
  const sort = state.sort === undefined ? undefined : SORTS[state.sort];
  if (state.sort !== undefined && sort === undefined) return null;
  if (state.available !== undefined && state.available !== "1") return null;
  const query: ApiListQuery = {};
  if (categoryId !== undefined) query.category = categoryId;
  if (state.q !== undefined) query.q = state.q;
  if (state.options.length > 0) query.option = state.options;
  if (state.parameters.length > 0) query.parameter = state.parameters;
  if (state.brands.length > 0) query.brand = state.brands;
  if (state.priceFrom !== undefined) query.priceMin = toGrosze(state.priceFrom);
  if (state.priceTo !== undefined) query.priceMax = toGrosze(state.priceTo);
  if (state.available !== undefined) query.available = true;
  if (sort !== undefined) query.sort = sort;
  if (state.page !== undefined) query.page = state.page;
  return query;
}

/**
 * The way back from „Nieprawidłowy filtr” of the listing at `basePath`. A price that is not whole zloty is the one cause
 * the store can see itself, so the link drops only that price when the rest passes the store's own checks
 * (`toApiQuery`). Otherwise it is the listing without filters and sort (with the phrase on `/szukaj`); on the home page
 * that is the catalog link the page already has, so there is none.
 */
export function invalidFilterExit(basePath: string, state: ListingState): { href: string; label: string } | undefined {
  const withoutBadPrice: ListingState = {
    ...state,
    priceFrom: state.priceFrom !== undefined && isWholeZloty(state.priceFrom) ? state.priceFrom : undefined,
    priceTo: state.priceTo !== undefined && isWholeZloty(state.priceTo) ? state.priceTo : undefined,
  };
  const badPrice = withoutBadPrice.priceFrom !== state.priceFrom || withoutBadPrice.priceTo !== state.priceTo;
  if (badPrice && toApiQuery(withoutBadPrice) !== null) {
    return { href: listingHref(basePath, withoutBadPrice), label: "Pokaż wyniki bez błędnej ceny" };
  }
  const plain = listingHref(basePath, { q: state.q, options: [], brands: [], parameters: [] });
  return plain === "/" ? undefined : { href: plain, label: "Pokaż wyniki bez filtrów" };
}

/**
 * The address of a listing: `basePath` (the listing on its first page: `/`, `/<category path>`, `/szukaj/<phrase>`)
 * on the page of the state, with the filters and the sort in the query, changed by `patch`. Every change leaves the
 * page out.
 */
export function listingHref(basePath: string, state: ListingState, patch: Partial<ListingState> = {}): string {
  const next = { ...state, page: undefined, ...patch };
  const params = new URLSearchParams();
  if (next.sort !== undefined) params.append("sort", next.sort);
  if (next.priceFrom !== undefined) params.append("cena-od", next.priceFrom);
  if (next.priceTo !== undefined) params.append("cena-do", next.priceTo);
  if (next.available !== undefined) params.append("dostepne", next.available);
  for (const option of next.options) params.append("o", option);
  appendFilterParams(params, next);
  if (next.category !== undefined) params.append("kategoria", next.category);
  const path = withPage(basePath, next.page);
  const search = params.toString();
  return search ? `${path}?${search}` : path;
}

const toggled = (list: string[], item: string) => (list.includes(item) ? list.filter((other) => other !== item) : [...list, item]);

export function toggleOption(state: ListingState, option: string): ListingState {
  return { ...state, options: toggled(state.options, option), page: undefined };
}

export function toggleBrand(state: ListingState, brand: string): ListingState {
  return { ...state, brands: toggled(state.brands, brand), page: undefined };
}

// The limits of the filters in the API (`BrandFilter::MAX_BRANDS`, `PairFilter::MAX_ENTRIES` and `MAX_NAMES`): a
// listing past them is a 400, so the filters offer no more.
const MAX_BRANDS = 20;
const MAX_PAIRS = 50;
const MAX_PAIR_NAMES = 5;

/** Whether one more brand may be chosen. */
export function canAddBrand(state: ListingState): boolean {
  return state.brands.length < MAX_BRANDS;
}

/** Whether the token `<name>:<value>` of an option or a parameter may join `chosen` (the tokens of its key). */
export function canAddPair(chosen: string[], token: string): boolean {
  const nameOf = (pair: string) => pair.slice(0, pair.indexOf(":"));
  const names = new Set(chosen.map(nameOf));
  return chosen.length < MAX_PAIRS && (names.has(nameOf(token)) || names.size < MAX_PAIR_NAMES);
}

/** `parameter` is the token `<name>:<value>`. */
export function toggleParameter(state: ListingState, parameter: string): ListingState {
  return { ...state, parameters: toggled(state.parameters, parameter), page: undefined };
}

/** No filters, but the phrase and the sort stay: they are not filters. */
export function clearedFilters(state: ListingState): ListingState {
  const cleared: ListingState = { options: [], brands: [], parameters: [] };
  if (state.q !== undefined) cleared.q = state.q;
  if (state.sort !== undefined) cleared.sort = state.sort;
  return cleared;
}

/** Filters (the ones „Wyczyść filtry” removes): axis values, brands, parameters, price, availability, the category of the search. */
export function hasFilters(state: ListingState): boolean {
  return state.options.length > 0 || state.brands.length > 0 || state.parameters.length > 0 || state.priceFrom !== undefined || state.priceTo !== undefined || state.available !== undefined || state.category !== undefined;
}

/** A sort or a filter other than the category: the page is `noindex` and its canonical address is the plain listing. */
export function isRefined(state: ListingState): boolean {
  return state.sort !== undefined || state.options.length > 0 || state.brands.length > 0 || state.parameters.length > 0 || state.priceFrom !== undefined || state.priceTo !== undefined || state.available !== undefined;
}

/** The sort the list has without `sort`: by relevance with a phrase, by name otherwise (what the API does too). */
export function defaultSort(state: ListingState): "trafnosc" | "nazwa" {
  return state.q !== undefined ? "trafnosc" : "nazwa";
}

/** The address of a category link of the panel: the category page on a listing, the same search with `kategoria` on a search. */
export function categoryFacetHref(mode: ListingMode, path: string, state: ListingState): string {
  return mode === "search" ? listingHref(searchHref(state.q ?? ""), state, { category: path }) : listingHref(categoryHref(path), state);
}
