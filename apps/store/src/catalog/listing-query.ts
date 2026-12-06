import type { components } from "@/api/schema";
import { categoryHref } from "./catalog-href";

type ProductSort = NonNullable<
  NonNullable<import("@/api/schema").operations["listProducts"]["parameters"]["query"]>["sort"]
>;

export type SearchParams = Record<string, string | string[] | undefined>;

/** `list` is `/` and `/c/<path>` (the category is in the path, a phrase is ignored), `search` is `/szukaj`. */
export type ListingMode = "list" | "search";

/**
 * The parameters of a listing as they stand in the URL, with the URL's own names and values (whole zloty, URL sort
 * names). Nothing is validated here except what the shape needs; the API judges the values.
 */
export type ListingState = {
  /** `q`: trimmed, at most 100 characters. Only on `/szukaj`. */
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
  /** `marka`, repeated: the brands, any of them. Absent rather than empty. */
  brands?: string[];
  /** `p`, repeated: `<name>:<value>` of product parameters. Absent rather than empty. */
  parameters?: string[];
  /** `kategoria`: the slug path of a category. Only on `/szukaj`. */
  category?: string;
  page?: string;
};

/** The query of `GET /api/v1/products`. Numbers stay strings: the API judges them, the client only forwards them. */
export type ApiListQuery = {
  category?: string;
  q?: string;
  option?: string[];
  brand?: string[];
  parameter?: string[];
  priceMin?: string;
  priceMax?: string;
  available?: true;
  sort?: ProductSort;
  page?: string;
};

export type ProductFacets = components["schemas"]["ProductFacets"];

const MAX_PHRASE = 100;
const MIN_PHRASE = 2;

const SORTS: Record<string, ProductSort> = {
  najnowsze: "newest",
  trafnosc: "relevance",
  nazwa: "name",
  "cena-rosnaco": "price_asc",
  "cena-malejaco": "price_desc",
};

// A repeated parameter (?page=1&page=2) counts as its first value; an empty one as absent (a form sends every field).
function first(value: string | string[] | undefined): string | undefined {
  const one = Array.isArray(value) ? value[0] : value;
  return one === undefined || one === "" ? undefined : one;
}

function all(value: string | string[] | undefined): string[] {
  return (Array.isArray(value) ? value : [value]).filter((item): item is string => item !== undefined && item !== "");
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

export function readListingState(query: SearchParams, mode: ListingMode): ListingState {
  const state: ListingState = { options: all(query.o) };
  const brands = all(query.marka);
  const parameters = all(query.p);
  if (brands.length > 0) state.brands = brands;
  if (parameters.length > 0) state.parameters = parameters;
  const sort = first(query.sort);
  const priceFrom = first(query["cena-od"]);
  const priceTo = first(query["cena-do"]);
  const available = first(query.dostepne);
  const page = first(query.page);
  if (sort !== undefined) state.sort = sort;
  if (priceFrom !== undefined) state.priceFrom = priceFrom;
  if (priceTo !== undefined) state.priceTo = priceTo;
  if (available !== undefined) state.available = available;
  if (page !== undefined) state.page = page;
  if (mode === "search") {
    const phrase = trimPhrase(first(query.q));
    if (phrase) state.q = [...phrase].slice(0, MAX_PHRASE).join("");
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
  if (state.brands !== undefined && state.brands.length > 0) query.brand = state.brands;
  if (state.parameters !== undefined && state.parameters.length > 0) query.parameter = state.parameters;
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
  const plain = listingHref(basePath, { q: state.q, options: [] });
  return plain === "/" ? undefined : { href: plain, label: "Pokaż wyniki bez filtrów" };
}

/** The address of a listing: `basePath` and the state, changed by `patch`. Every change leaves `page` out. */
export function listingHref(basePath: string, state: ListingState, patch: Partial<ListingState> = {}): string {
  const next = { ...state, page: undefined, ...patch };
  const params = new URLSearchParams();
  if (next.q !== undefined) params.append("q", next.q);
  if (next.sort !== undefined) params.append("sort", next.sort);
  if (next.priceFrom !== undefined) params.append("cena-od", next.priceFrom);
  if (next.priceTo !== undefined) params.append("cena-do", next.priceTo);
  if (next.available !== undefined) params.append("dostepne", next.available);
  for (const option of next.options) params.append("o", option);
  for (const brand of next.brands ?? []) params.append("marka", brand);
  for (const parameter of next.parameters ?? []) params.append("p", parameter);
  if (next.category !== undefined) params.append("kategoria", next.category);
  if (next.page !== undefined) params.append("page", next.page);
  const search = params.toString();
  return search ? `${basePath}?${search}` : basePath;
}

/** The repeated filters of the URL: axis values (`o`), brands (`marka`) and product parameters (`p`). */
export type ValueFilter = "options" | "brands" | "parameters";

export function toggleValue(state: ListingState, key: ValueFilter, value: string): ListingState {
  const values = state[key] ?? [];
  return { ...state, [key]: values.includes(value) ? values.filter((item) => item !== value) : [...values, value], page: undefined };
}

const hasValues = (state: ListingState) => state.options.length > 0 || (state.brands?.length ?? 0) > 0 || (state.parameters?.length ?? 0) > 0;

/** No filters, but the phrase and the sort stay: they are not filters. */
export function clearedFilters(state: ListingState): ListingState {
  const cleared: ListingState = { options: [] };
  if (state.q !== undefined) cleared.q = state.q;
  if (state.sort !== undefined) cleared.sort = state.sort;
  return cleared;
}

/** Filters (the ones „Wyczyść filtry” removes): axis values, brands, parameters, price, availability, the category of the search. */
export function hasFilters(state: ListingState): boolean {
  return hasValues(state) || state.priceFrom !== undefined || state.priceTo !== undefined || state.available !== undefined || state.category !== undefined;
}

/** A sort or a filter other than the category: the page is `noindex` and its canonical address is the plain listing. */
export function isRefined(state: ListingState): boolean {
  return state.sort !== undefined || hasValues(state) || state.priceFrom !== undefined || state.priceTo !== undefined || state.available !== undefined;
}

/** The sort the list has without `sort`: by relevance with a phrase, by name otherwise (what the API does too). */
export function defaultSort(state: ListingState): "trafnosc" | "nazwa" {
  return state.q !== undefined ? "trafnosc" : "nazwa";
}

/** The address of a category link of the panel: the category page on a listing, the same search with `kategoria` on `/szukaj`. */
export function categoryFacetHref(mode: ListingMode, path: string, state: ListingState): string {
  return mode === "search" ? listingHref("/szukaj", state, { category: path }) : listingHref(categoryHref(path), state);
}
