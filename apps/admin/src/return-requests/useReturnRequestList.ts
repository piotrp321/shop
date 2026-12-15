import { computed, ref, watch } from "vue";
import { getApiClient } from "@/api/client";
import { problemDetail, violationsOf } from "@/api/problem";
import type { components } from "@/api/schema";
import { customerIdParam } from "@/composables/customerIdParam";
import { OVERLOAD_MESSAGE } from "@/composables/listOverload";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";
import { type ListParam, useListUrlState } from "@/composables/useListUrlState";
import { type ExportFilters, exportFilters } from "@/csv/csvExport";
import type { ReturnRequestKind, ReturnRequestStatus } from "@/return-requests/format";

export type ReturnRequestListItem = components["schemas"]["BackofficeReturnRequestListItem"];

/** The status filter of the list: one status, or every request. */
export type StatusFilter = ReturnRequestStatus | "all";
export type KindFilter = ReturnRequestKind | "all";

export const FORBIDDEN_MESSAGE = "Nie masz dostępu do zgłoszeń.";
export const EMPTY_SUBMITTED_MESSAGE = "Nie ma zgłoszeń czekających na decyzję.";
export const EMPTY_MESSAGE = "Nie ma jeszcze zgłoszeń.";

/** The longest search the API takes (ReturnRequestSearch::MAX_LENGTH); its format is the API's to judge. */
export const MAX_SEARCH_LENGTH = 30;
export const SEARCH_HINT = "Numer zgłoszenia (R-100001/1) albo zamówienia (R-100001). Enter wyszukuje.";

/** The page sizes of the list; 25 is the default of the API, so it is not sent. */
export const PER_PAGE_OPTIONS = [10, 25, 50];
export const DEFAULT_PER_PAGE = 25;
/** The list opens on the queue: the requests that wait for a decision, oldest first. */
export const DEFAULT_STATUS: StatusFilter = "submitted";

const STATUSES: readonly StatusFilter[] = ["submitted", "accepted", "rejected", "all"];
const KINDS: readonly KindFilter[] = ["withdrawal", "complaint", "all"];

/** The trimmed term, null when it is blank or longer than the API takes. */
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
      return violationsOf(body)[0]?.title ?? problemDetail(body) ?? `Nieprawidłowe parametry listy (HTTP ${status}).`;
    case 503:
      return OVERLOAD_MESSAGE;
    default:
      return `Nie udało się pobrać zgłoszeń (HTTP ${status}).`;
  }
}

/**
 * The return and complaint requests (docs/features/post-sale/spec.md, „Panel”): the queue of the ones that wait (the
 * default, oldest first) or the requests of another status or all of them (newest first, the order is the API's), with a
 * search by the number of a request or of an order (applied with Enter), a filter of the kind, the requests of one
 * customer (from the customer card) and a page size. They live in the address (`useListUrlState`: `q`, `status`, `kind`,
 * `customerId`, `perPage`), the paging is `useCursorPager`. The panel computes nothing.
 */
export function useReturnRequestList() {
  const url = useListUrlState({
    q: { parse: validTerm, fallback: null } satisfies ListParam<string, null>,
    status: {
      parse: (raw) => STATUSES.find((status) => status === raw) ?? null,
      fallback: DEFAULT_STATUS,
    } satisfies ListParam<StatusFilter, StatusFilter>,
    kind: {
      parse: (raw) => KINDS.find((kind) => kind === raw) ?? null,
      fallback: "all",
    } satisfies ListParam<KindFilter, KindFilter>,
    customerId: customerIdParam,
    perPage: {
      parse: (raw) => PER_PAGE_OPTIONS.find((size) => String(size) === raw) ?? null,
      fallback: DEFAULT_PER_PAGE,
    } satisfies ListParam<number, number>,
  });

  async function fetchPage({ query, after, signal }: PageRequest<typeof url.query.value>): Promise<PageResult<ReturnRequestListItem>> {
    const apiQuery: { q?: string; status?: ReturnRequestStatus; kind?: ReturnRequestKind; customerId?: string; after?: string; perPage?: number } = {};
    if (query.q !== null) {
      apiQuery.q = query.q;
    }
    if (query.status !== "all") {
      apiQuery.status = query.status;
    }
    if (query.kind !== "all") {
      apiQuery.kind = query.kind;
    }
    if (query.customerId !== null) {
      apiQuery.customerId = query.customerId;
    }
    if (query.perPage !== DEFAULT_PER_PAGE) {
      apiQuery.perPage = query.perPage;
    }
    if (after) {
      apiQuery.after = after;
    }
    try {
      const result = await getApiClient().GET("/api/v1/admin/return-requests", { params: { query: apiQuery }, signal });
      if (result.data) {
        return { items: result.data.items, next: result.data.nextCursor, total: result.data.total };
      }
      return { error: failureMessage(result.response.status, result.error), forbidden: result.response.status === 403, status: result.response.status };
    } catch {
      return { error: "Nie udało się pobrać zgłoszeń. Sprawdź połączenie z API." };
    }
  }

  const pager = useCursorPager(fetchPage, url.query, url.pager);

  // What the staff member typed; it reaches the list only through `submitSearch`, or from the address.
  const search = ref(url.address.value.q ?? "");
  // The address changed from outside (a tile, the menu, Back): it is the new truth, also for the field.
  watch(url.address, (address) => {
    search.value = address.q ?? "";
  });

  /** Searches for what is typed (Enter): the trimmed term, or every request when it is blank; the same term loads the list again. */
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

  const status = computed(() => url.query.value.status);
  const kind = computed(() => url.query.value.kind);
  /** A search or a filter other than the queue of all kinds is set: „Wyczyść filtry” shows. */
  const customerId = computed(() => url.query.value.customerId);
  const filtered = computed(() => url.query.value.q !== null || status.value !== DEFAULT_STATUS || kind.value !== "all" || customerId.value !== null);
  /** The filters set: the number on „Filtry” below 640 px. */
  const filterCount = computed(() => (status.value !== DEFAULT_STATUS ? 1 : 0) + (kind.value !== "all" ? 1 : 0) + (customerId.value !== null ? 1 : 0));

  /** The filters of „Eksportuj CSV”: the search, the status, the kind (not „Wszystkie”) and the customer of the list, without the paging. */
  function filtersOfExport(): ExportFilters {
    const { q, status: selectedStatus, kind: selectedKind, customerId: selectedCustomer } = url.query.value;
    return exportFilters({
      q: q ?? undefined,
      status: selectedStatus === "all" ? undefined : selectedStatus,
      kind: selectedKind === "all" ? undefined : selectedKind,
      customerId: selectedCustomer ?? undefined,
    });
  }

  return {
    exportFilters: filtersOfExport,
    search,
    submitSearch,
    filterCount,
    query: url.query,
    status,
    kind,
    customerId,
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
    setStatus: (selected: StatusFilter) => url.set({ status: selected }),
    setKind: (selected: KindFilter) => url.set({ kind: selected }),
    setPerPage: (size: number) => url.set({ perPage: size }),
    /** Drops the customer: the requests of every customer again. */
    clearCustomer: () => url.set({ customerId: null }),
    clearFilters: () => {
      search.value = "";
      url.clear();
    },
    goNext: pager.goNext,
    goPrevious: pager.goPrevious,
    retry: pager.retry,
  };
}
