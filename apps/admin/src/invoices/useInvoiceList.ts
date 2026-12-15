import { computed, ref, watch } from "vue";
import { getApiClient } from "@/api/client";
import type { components, operations } from "@/api/schema";
import { problemDetail, violationsOf } from "@/api/problem";
import { useDayPreset, useDayRangeFields, validDay } from "@/composables/dayRange";
import { OVERLOAD_MESSAGE } from "@/composables/listOverload";
import { type SortOption, sortParam } from "@/composables/listSort";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";
import { type ListParam, useListUrlState } from "@/composables/useListUrlState";
import { type InvoiceKind, KIND_OPTIONS, KSEF_STATUS_OPTIONS, type KsefStatus } from "./format";

export type InvoiceListItem = components["schemas"]["BackofficeInvoiceListItem"];

/** The longest search the field takes; the API decides whether it is a number of a document, of an order or a NIP. */
export const MAX_SEARCH_LENGTH = 64;

export const SEARCH_HINT = "Pełny numer dokumentu (FV/1/12/2026), numer zamówienia (R-100001) albo NIP. Enter wyszukuje.";

export const FORBIDDEN_MESSAGE = "Nie masz dostępu do faktur.";
export const EMPTY_MESSAGE = "Nie ma jeszcze faktur.";

export const PER_PAGE_OPTIONS = [10, 25, 50];
export const DEFAULT_PER_PAGE = 25;

export type InvoiceSort = NonNullable<NonNullable<operations["listBackofficeInvoices"]["parameters"]["query"]>["sort"]>;

export const DEFAULT_INVOICE_SORT: InvoiceSort = "-issuedAt";

const INVOICE_SORTS: readonly SortOption<InvoiceSort>[] = [
  { value: "-issuedAt", label: "Najnowsze" },
  { value: "issuedAt", label: "Najstarsze" },
  { value: "-total", label: "Najwyższa kwota" },
  { value: "total", label: "Najniższa kwota" },
];

export const TOTAL_FILTER_SORT_MESSAGE = "Kwoty nie da się sortować przy filtrach typu, statusu KSeF, dat i klienta (chyba że przy wyszukiwaniu).";

/** The longest id of a customer the API takes. */
const MAX_CUSTOMER_ID_LENGTH = 255;
/** Control characters, and the line and paragraph separators, which the API refuses in a customer id. */
const CONTROL = /[\p{Cc}\u{2028}\u{2029}]/u;

const byTotal = (sort: InvoiceSort) => sort === "-total" || sort === "total";

interface InvoiceQuery {
  q?: string;
  kind?: InvoiceKind;
  ksefStatus?: KsefStatus;
  issuedFrom?: string;
  issuedTo?: string;
  customerId?: string;
  sort?: InvoiceSort;
  after?: string;
  perPage?: number;
}

/** The trimmed term, null when it is blank or longer than the field takes; its format is the API's to judge. */
function validTerm(text: string): string | null {
  const term = text.trim();
  return term !== "" && [...term].length <= MAX_SEARCH_LENGTH ? term : null;
}

/** What a failed page says: a 400 says the reason the API gave (a search in no format it takes), the rest by its status. */
function failureMessage(status: number, body: unknown): string {
  switch (status) {
    case 403:
      return FORBIDDEN_MESSAGE;
    case 400:
      return violationsOf(body)[0]?.title ?? problemDetail(body) ?? `Nieprawidłowe parametry wyszukiwania (HTTP ${status}).`;
    case 503:
      return OVERLOAD_MESSAGE;
    default:
      return `Nie udało się pobrać faktur (HTTP ${status}).`;
  }
}

/**
 * The invoice list of the panel (docs/features/invoicing/spec.md, F14): a search by the whole number of a document, of
 * an order or a NIP (applied with Enter), the filters of the kind, of the state in KSeF, of the customer (from the customer
 * card) and of the days of the issue (a preset or an own range)
 * (applied as soon as chosen; an end before the start is not applied and says why), an order (by the issue or by the
 * gross; the gross takes no filter outside a search, which the API refuses) and a page size. They live in the address
 * (`useListUrlState`) and the paging is `useCursorPager`. The panel computes nothing: it shows what the API sent.
 */
export function useInvoiceList() {
  const url = useListUrlState({
    q: { parse: validTerm, fallback: null } satisfies ListParam<string, null>,
    kind: {
      parse: (raw) => KIND_OPTIONS.find((option) => option.value === raw)?.value ?? null,
      fallback: null,
    } satisfies ListParam<InvoiceKind, null>,
    ksefStatus: {
      parse: (raw) => KSEF_STATUS_OPTIONS.find((option) => option.value === raw)?.value ?? null,
      fallback: null,
    } satisfies ListParam<KsefStatus, null>,
    issuedFrom: { parse: validDay, fallback: null } satisfies ListParam<string, null>,
    issuedTo: { parse: validDay, fallback: null } satisfies ListParam<string, null>,
    // The documents of one customer, from the customer card; the API judges the id (an unknown one gives no rows), and
    // an id it would refuse (empty, too long, control characters) is dropped like any other wrong value of the address.
    customerId: {
      parse: (raw) => (raw !== "" && [...raw].length <= MAX_CUSTOMER_ID_LENGTH && !CONTROL.test(raw) ? raw : null),
      fallback: null,
    } satisfies ListParam<string, null>,
    sort: sortParam(INVOICE_SORTS, DEFAULT_INVOICE_SORT),
    perPage: {
      parse: (raw) => PER_PAGE_OPTIONS.find((size) => String(size) === raw) ?? null,
      fallback: DEFAULT_PER_PAGE,
    } satisfies ListParam<number, number>,
  });

  type Query = typeof url.query.value;

  /** The filters set, the days counting as one: the number on „Filtry” below 640 px. */
  const filterCount = (query: Query) =>
    [query.kind, query.ksefStatus, query.issuedFrom ?? query.issuedTo, query.customerId].filter((value) => value !== null).length;
  const hasFilter = (query: Query) => filterCount(query) > 0;
  /** The gross takes a filter only with a search: the API refuses the rest (no index serves both). */
  const refusesTotal = (query: Query) => query.q === null && hasFilter(query);
  const effectiveSort = (query: Query): InvoiceSort => (refusesTotal(query) && byTotal(query.sort) ? DEFAULT_INVOICE_SORT : query.sort);

  const sort = computed(() => effectiveSort(url.query.value));

  const sortOptions = computed<SortOption<InvoiceSort>[]>(() =>
    INVOICE_SORTS.map((option) => (byTotal(option.value) && refusesTotal(url.query.value) ? { ...option, disabledReason: TOTAL_FILTER_SORT_MESSAGE } : option)),
  );

  async function fetchPage({ query, after, signal }: PageRequest<Query>): Promise<PageResult<InvoiceListItem>> {
    const apiQuery: InvoiceQuery = {};
    if (query.q !== null) {
      apiQuery.q = query.q;
    }
    if (query.kind !== null) {
      apiQuery.kind = query.kind;
    }
    if (query.ksefStatus !== null) {
      apiQuery.ksefStatus = query.ksefStatus;
    }
    if (query.issuedFrom !== null) {
      apiQuery.issuedFrom = query.issuedFrom;
    }
    if (query.issuedTo !== null) {
      apiQuery.issuedTo = query.issuedTo;
    }
    if (query.customerId !== null) {
      apiQuery.customerId = query.customerId;
    }
    const effective = effectiveSort(query);
    if (effective !== DEFAULT_INVOICE_SORT) {
      apiQuery.sort = effective;
    }
    if (query.perPage !== DEFAULT_PER_PAGE) {
      apiQuery.perPage = query.perPage;
    }
    if (after) {
      apiQuery.after = after;
    }
    try {
      const result = await getApiClient().GET("/api/v1/admin/invoices", { params: { query: apiQuery }, signal });
      if (result.data) {
        return { items: result.data.items, next: result.data.nextCursor, total: result.data.total };
      }
      return { error: failureMessage(result.response.status, result.error), forbidden: result.response.status === 403, status: result.response.status };
    } catch {
      return { error: "Nie udało się pobrać faktur. Sprawdź połączenie z API." };
    }
  }

  const pager = useCursorPager(fetchPage, url.query, url.pager);

  // What the staff member typed; it reaches the list only through `submitSearch`, or from the address.
  const search = ref(url.address.value.q ?? "");
  const days = useDayRangeFields(() => ({ from: url.query.value.issuedFrom, to: url.query.value.issuedTo }));
  const { customRange, dayPreset, selectDayPreset } = useDayPreset(days, () => ({ from: url.query.value.issuedFrom, to: url.query.value.issuedTo }), () => applyRange());

  // The address changed from outside: it is the new truth, also for what is in the fields.
  watch(url.address, (address) => {
    search.value = address.q ?? "";
    days.sync();
    // An address without days (the menu, Back, the customer card) closes an empty „Własny zakres”.
    if (url.query.value.issuedFrom === null && url.query.value.issuedTo === null) {
      customRange.value = false;
    }
  });

  const filtered = computed(() => url.query.value.q !== null || hasFilter(url.query.value));

  /** Applies a change of the filters; the gross cannot be sorted with one outside a search, so it returns to the newest first. */
  function setFilters(change: Partial<Pick<Query, "kind" | "ksefStatus" | "issuedFrom" | "issuedTo" | "customerId">>): void {
    const next = { ...url.query.value, ...change };
    url.set(byTotal(url.query.value.sort) && refusesTotal(next) ? { ...change, sort: DEFAULT_INVOICE_SORT } : change);
  }

  function selectKind(kind: InvoiceKind | null): void {
    setFilters({ kind });
  }

  function selectKsefStatus(ksefStatus: KsefStatus | null): void {
    setFilters({ ksefStatus });
  }

  /** Drops the customer: the documents of every customer again. */
  function clearCustomer(): void {
    setFilters({ customerId: null });
  }

  /** Applies the days in the fields, unless the end is before the start. */
  function applyRange(): void {
    if (days.rangeError.value === null) {
      setFilters({ issuedFrom: days.fromDay.value, issuedTo: days.toDay.value });
    }
  }

  /** A day chosen in „Od” (`YYYY-MM-DD`, or "" when it is cleared). */
  function setIssuedFrom(day: string): void {
    days.fromField.value = day;
    applyRange();
  }

  /** A day chosen in „Do” (`YYYY-MM-DD`, or "" when it is cleared). */
  function setIssuedTo(day: string): void {
    days.toField.value = day;
    applyRange();
  }

  function setSort(selected: string): void {
    url.set({ sort: INVOICE_SORTS.find((option) => option.value === selected)?.value ?? DEFAULT_INVOICE_SORT });
  }

  function setPerPage(size: number): void {
    url.set({ perPage: size });
  }

  /** Searches for what is typed (Enter): the trimmed term, or all documents when it is blank; the same term loads the list again. */
  function submitSearch(): void {
    const term = validTerm(search.value);
    if (term === null && search.value.trim() !== "") {
      return;
    }
    if (term === url.query.value.q) {
      void pager.refresh();
      return;
    }
    url.set({ q: term });
  }

  /** Drops the search, the filters, the order and the page size: the address is `/invoices` again. */
  function clearFilters(): void {
    search.value = "";
    customRange.value = false;
    days.fromField.value = "";
    days.toField.value = "";
    url.clear();
  }

  return {
    search,
    issuedFromField: days.fromField,
    issuedToField: days.toField,
    rangeError: days.rangeError,
    dayBounds: days.dayBounds,
    dayPreset,
    filterCount: computed(() => filterCount(url.query.value)),
    query: url.query,
    sort,
    sortOptions,
    filtered,
    items: pager.items,
    loading: pager.loading,
    loaded: pager.loaded,
    error: pager.error,
    forbidden: pager.forbidden,
    hasPrevious: pager.hasPrevious,
    hasNext: pager.hasNext,
    pageNumber: pager.pageNumber,
    range: pager.range,
    total: pager.total,
    selectKind,
    selectKsefStatus,
    selectDayPreset,
    clearCustomer,
    setIssuedFrom,
    setIssuedTo,
    setSort,
    setPerPage,
    submitSearch,
    clearFilters,
    goNext: pager.goNext,
    goPrevious: pager.goPrevious,
    retry: pager.retry,
  };
}
