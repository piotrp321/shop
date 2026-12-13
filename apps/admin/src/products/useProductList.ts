import { computed, ref, type Ref, watch } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import type { CategoryTreeNode } from "@/composables/useCategoryTree";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";
import { DEFAULT_PRODUCT_SORT, PRODUCT_SORT_OPTIONS, type ProductListSort, type SortOption, sortParam } from "@/composables/listSort";
import { type ListParam, useListUrlState } from "@/composables/useListUrlState";
import { MAX_NAME_SEARCH_LENGTH, NAME_SEARCH_DEBOUNCE_MS, useNameSearch, validNameTerm } from "@/composables/useNameSearch";
import { OVERLOAD_MESSAGE } from "@/composables/listOverload";
import { type ExportFilters, exportFilters } from "@/csv/csvExport";
import { MAX_BRANDS, validBrand } from "./brands";

export type ProductListItem = components["schemas"]["ProductListItemResponse"];
export type ProductStatus = ProductListItem["status"];
export type Availability = "available" | "unavailable";
export type ProductView = "list" | "grid";

/** The orders of the product list of the panel: the shared ones and the two by price (the search index only). */
export const LIST_SORT_OPTIONS: readonly SortOption<ProductListSort>[] = [
  ...PRODUCT_SORT_OPTIONS,
  { value: "price", label: "Cena rosnąco" },
  { value: "-price", label: "Cena malejąco" },
];

/** The rules of the search by name are in `useNameSearch`. */
export const MAX_SEARCH_LENGTH = MAX_NAME_SEARCH_LENGTH;
export const SEARCH_DEBOUNCE_MS = NAME_SEARCH_DEBOUNCE_MS;

/** The page sizes of the list; 25 is the default of the API, so it is not sent. */
export const PER_PAGE_OPTIONS = [10, 25, 50];
export const DEFAULT_PER_PAGE = 25;

export const FORBIDDEN_MESSAGE = "Nie masz dostępu do produktów.";
export const EMPTY_MESSAGE = "Nie ma jeszcze produktów.";

/** The tree of the category filter, as `useCategoryTree` gives it: `loaded` is true when the attempt to load it is over. */
export interface CategoryLookup {
  nodes: Ref<CategoryTreeNode[]>;
  loaded: Ref<boolean>;
}

interface ProductQuery {
  q?: string;
  category?: string;
  status?: ProductStatus;
  images?: "none";
  availability?: Availability;
  priceMin?: number;
  priceMax?: number;
  brand?: string[];
  sort?: ProductListSort;
  imageSize?: "listing";
  after?: string;
  perPage?: number;
}

/** The brands of the address: several in one parameter, each percent-encoded and joined by commas (a brand may hold a comma). */
function parseBrands(raw: string): string[] | null {
  const brands = [...new Set(raw.split(",").map((part) => validBrand(safeDecode(part)) ?? ""))].filter((brand) => brand !== "");
  return brands.length === 0 ? null : brands.slice(0, MAX_BRANDS);
}

function safeDecode(part: string): string {
  try {
    return decodeURIComponent(part);
  } catch {
    return "";
  }
}

/** A price of the address: whole grosze. */
function parseGrosze(raw: string): number | null {
  return /^\d{1,12}$/.test(raw) ? Number(raw) : null;
}

export const PRICE_FILTER_UNAVAILABLE_MESSAGE = "Filtry dostępności, ceny i marki oraz sortowanie po cenie wymagają indeksu wyszukiwania, który chwilowo nie odpowiada.";

function failureMessage(status: number): string {
  switch (status) {
    case 403:
      return FORBIDDEN_MESSAGE;
    case 404:
      return "Wybrana kategoria już nie istnieje. Wybierz inną.";
    case 400:
      return `Nieprawidłowe parametry wyszukiwania (HTTP ${status}).`;
    case 503:
      return OVERLOAD_MESSAGE;
    default:
      return `Nie udało się pobrać produktów (HTTP ${status}).`;
  }
}

function categoryIds(nodes: CategoryTreeNode[]): Set<string> {
  const ids = new Set<string>();
  const walk = (level: CategoryTreeNode[]) => {
    for (const node of level) {
      ids.add(node.key);
      walk(node.children);
    }
  };
  walk(nodes);
  return ids;
}

/**
 * The product list: a search by name (from two characters, after a pause in typing), a category filter (also its
 * subcategories: the API does that), a status filter (null: all), a filter of the images (`images=none`: only the products without images; null: all), an order (`sort`: by name or by the last change, either
 * way; not a filter) and a page size (10, 25 or 50). The search, the filters, the order and the page size live in the address (`useListUrlState`: read on entering and on a change from outside, written
 * when changed; only the applied search goes there, not what is being typed) and the paging is `useCursorPager`
 * (cursor stack, late answers, retry, what a failure leaves on the screen). What stays here is the request to the API,
 * its messages; the search by name, with its pause and length rules, is `useNameSearch`. `categories` is the tree of the filter: a category of
 * the address that it does not have is skipped (the API would answer 404), and the list waits for it only when the address
 * has a category. Without it a category is taken as it comes.
 */
export function useProductList(categories?: CategoryLookup) {
  const known = computed(() => (categories ? categoryIds(categories.nodes.value) : null));

  const url = useListUrlState({
    q: { parse: validNameTerm, fallback: null } satisfies ListParam<string, null>,
    category: {
      parse: (raw) => raw,
      fallback: null,
      confirm: categories ? (id) => (categories.loaded.value ? (known.value?.has(id) ?? false) : undefined) : undefined,
    } satisfies ListParam<string, null>,
    status: {
      parse: (raw) => (raw === "draft" || raw === "published" ? raw : null),
      fallback: null,
    } satisfies ListParam<ProductStatus, null>,
    // The filter of the images has one value: only the products without images. The API takes `images=none` and nothing else.
    images: {
      parse: (raw) => (raw === "none" ? raw : null),
      fallback: null,
    } satisfies ListParam<"none", null>,
    // The filters of the search index only (availability, price, brand) and the view (null: the table).
    availability: {
      parse: (raw) => (raw === "available" || raw === "unavailable" ? raw : null),
      fallback: null,
    } satisfies ListParam<Availability, null>,
    priceMin: { parse: parseGrosze, fallback: null } satisfies ListParam<number, null>,
    priceMax: { parse: parseGrosze, fallback: null } satisfies ListParam<number, null>,
    brand: {
      parse: parseBrands,
      fallback: null,
      format: (brands: string[]) => brands.map(encodeURIComponent).join(","),
    } satisfies ListParam<string[], null>,
    view: {
      parse: (raw) => (raw === "grid" ? raw : null),
      fallback: null,
    } satisfies ListParam<"grid", null>,
    sort: sortParam(LIST_SORT_OPTIONS, DEFAULT_PRODUCT_SORT),
    perPage: {
      parse: (raw) => PER_PAGE_OPTIONS.find((size) => String(size) === raw) ?? null,
      fallback: DEFAULT_PER_PAGE,
    } satisfies ListParam<number, number>,
  });

  const name = useNameSearch({ initial: url.address.value.q, apply: (term) => url.set({ q: term }) });

  /** The search, the filters and the order of the list as the API takes them: the default order is not sent. */
  function filterParams(query: typeof url.query.value): ProductQuery {
    const apiQuery: ProductQuery = {};
    if (query.q !== null) {
      apiQuery.q = query.q;
    }
    if (query.category !== null) {
      apiQuery.category = query.category;
    }
    if (query.status !== null) {
      apiQuery.status = query.status;
    }
    if (query.images !== null) {
      apiQuery.images = query.images;
    }
    if (query.availability !== null) {
      apiQuery.availability = query.availability;
    }
    if (query.priceMin !== null) {
      apiQuery.priceMin = query.priceMin;
    }
    if (query.priceMax !== null) {
      apiQuery.priceMax = query.priceMax;
    }
    if (query.brand !== null) {
      apiQuery.brand = query.brand;
    }
    if (query.sort !== DEFAULT_PRODUCT_SORT) {
      apiQuery.sort = query.sort;
    }
    return apiQuery;
  }

  /** The request has something that only the search index can answer: the API then answers 503 when the index is down. */
  function needsIndex(query: typeof url.query.value): boolean {
    return query.availability !== null || query.priceMin !== null || query.priceMax !== null || query.brand !== null || query.sort === "price" || query.sort === "-price";
  }

  // The status of the last answer that was an error, so that the view can offer „Wyczyść filtry” for the refusal of a new filter.
  const lastStatus = ref<number | null>(null);

  async function fetchPage({ query, after, signal }: PageRequest<typeof url.query.value>): Promise<PageResult<ProductListItem>> {
    const apiQuery = filterParams(query);
    if (query.perPage !== DEFAULT_PER_PAGE) {
      apiQuery.perPage = query.perPage;
    }
    if (query.view === "grid") {
      apiQuery.imageSize = "listing";
    }
    if (after) {
      apiQuery.after = after;
    }
    try {
      const result = await getApiClient().GET("/api/v1/admin/products", { params: { query: apiQuery }, signal });
      if (result.data) {
        lastStatus.value = null;
        return { items: result.data.items, next: result.data.next, total: result.data.total, degraded: result.data.degraded };
      }
      lastStatus.value = result.response.status;
      if (result.response.status === 503 && needsIndex(query)) {
        // The API names what is not available in Polish (`detail`); without it the panel says so itself.
        const detail = (result.error as { detail?: unknown } | undefined)?.detail;
        return { error: typeof detail === "string" && detail !== "" ? detail : PRICE_FILTER_UNAVAILABLE_MESSAGE };
      }
      return { error: failureMessage(result.response.status), forbidden: result.response.status === 403, status: result.response.status };
    } catch {
      lastStatus.value = null;
      return { error: "Nie udało się pobrać produktów. Sprawdź połączenie z API." };
    }
  }

  const pager = useCursorPager(fetchPage, url.query, url.pager);

  // The address changed from outside: it is the new truth, also for what is in the field.
  watch(url.address, (address) => name.setFromAddress(address.q));

  /** A filter that only the index has (not the sort by price: that is no filter). */
  const needsIndexFilter = computed(() => url.query.value.availability !== null || url.query.value.priceMin !== null || url.query.value.priceMax !== null || url.query.value.brand !== null);
  const filtered = computed(
    () =>
      url.query.value.q !== null ||
      url.query.value.category !== null ||
      url.query.value.status !== null ||
      url.query.value.images !== null ||
      needsIndexFilter.value,
  );
  /** The export has no availability, price or brand filter and no sort by price: the button is off and says why. */
  /** The answer was 503 for a request that has something only the index can answer: „Wyczyść filtry” is a way out. */
  const indexRefusal = computed(() => lastStatus.value === 503 && needsIndex(url.query.value));

  function selectCategory(id: string | null): void {
    url.set({ category: id });
  }

  function selectStatus(value: ProductStatus | null): void {
    url.set({ status: value });
  }

  function selectImages(value: "none" | null): void {
    url.set({ images: value });
  }

  function selectAvailability(value: Availability | null): void {
    url.set({ availability: value });
  }

  /** The price range in grosze; null is open on that side. */
  function selectPrice(min: number | null, max: number | null): void {
    url.set({ priceMin: min, priceMax: max });
  }

  function selectBrands(brands: string[]): void {
    url.set({ brand: brands.length === 0 ? null : brands.slice(0, MAX_BRANDS) });
  }

  function setView(view: ProductView): void {
    url.set({ view: view === "grid" ? "grid" : null });
  }

  function setSort(sort: string): void {
    url.set({ sort: LIST_SORT_OPTIONS.find((option) => option.value === sort)?.value ?? DEFAULT_PRODUCT_SORT });
  }

  function setPerPage(size: number): void {
    url.set({ perPage: size });
  }

  /**
   * The filters of both exports of the list (products and prices): the search, the filters and the order the list has now
   * (docs/features/csv-transfer/spec.md, P1).
   */
  function filtersOfExport(): ExportFilters {
    const { brand, ...filters } = filterParams(url.query.value);
    // The values of an export filter are texts: the brands go one per line (a brand has no line break).
    return exportFilters(brand === undefined ? filters : { ...filters, brand: brand.join("\n") });
  }

  /** Drops the search, the filters, the order and the page size; the view stays (it is not a filter). */
  function clearFilters(): void {
    name.reset();
    const view = url.query.value.view;
    url.clear();
    if (view !== null) {
      url.set({ view });
    }
  }

  return {
    search: name.search,
    searchTooShort: name.tooShort,
    searchHint: name.hint,
    query: url.query,
    filtered,
    items: pager.items,
    loading: pager.loading,
    loaded: pager.loaded,
    error: pager.error,
    forbidden: pager.forbidden,
    degraded: pager.degraded,
    refresh: pager.refresh,
    hasPrevious: pager.hasPrevious,
    hasNext: pager.hasNext,
    pageNumber: pager.pageNumber,
    range: pager.range,
    total: pager.total,
    selectCategory,
    selectStatus,
    selectImages,
    selectAvailability,
    selectPrice,
    selectBrands,
    setView,
    indexRefusal,
    sortOptions: LIST_SORT_OPTIONS,
    setSort,
    setPerPage,
    clearFilters,
    goNext: pager.goNext,
    goPrevious: pager.goPrevious,
    retry: pager.retry,
    exportFilters: filtersOfExport,
  };
}
