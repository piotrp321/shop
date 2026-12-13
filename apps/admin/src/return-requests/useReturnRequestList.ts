import { computed } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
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

/** The page sizes of the list; 25 is the default of the API, so it is not sent. */
export const PER_PAGE_OPTIONS = [10, 25, 50];
export const DEFAULT_PER_PAGE = 25;
/** The list opens on the queue: the requests that wait for a decision, oldest first. */
export const DEFAULT_STATUS: StatusFilter = "submitted";

const STATUSES: readonly StatusFilter[] = ["submitted", "accepted", "rejected", "all"];
const KINDS: readonly KindFilter[] = ["withdrawal", "complaint", "all"];

function failureMessage(status: number): string {
  switch (status) {
    case 403:
      return FORBIDDEN_MESSAGE;
    case 400:
      return `Nieprawidłowe parametry listy (HTTP ${status}).`;
    case 503:
      return OVERLOAD_MESSAGE;
    default:
      return `Nie udało się pobrać zgłoszeń (HTTP ${status}).`;
  }
}

/**
 * The return and complaint requests (docs/features/post-sale/spec.md, „Panel”): the queue of the ones that wait (the
 * default, oldest first) or the requests of another status or all of them (newest first, the order is the API's), with a
 * filter of the kind and a page size. The filters live in the address (`useListUrlState`: `status`, `kind`, `perPage`),
 * the paging is `useCursorPager`. The panel computes nothing.
 */
export function useReturnRequestList() {
  const url = useListUrlState({
    status: {
      parse: (raw) => STATUSES.find((status) => status === raw) ?? null,
      fallback: DEFAULT_STATUS,
    } satisfies ListParam<StatusFilter, StatusFilter>,
    kind: {
      parse: (raw) => KINDS.find((kind) => kind === raw) ?? null,
      fallback: "all",
    } satisfies ListParam<KindFilter, KindFilter>,
    perPage: {
      parse: (raw) => PER_PAGE_OPTIONS.find((size) => String(size) === raw) ?? null,
      fallback: DEFAULT_PER_PAGE,
    } satisfies ListParam<number, number>,
  });

  async function fetchPage({ query, after, signal }: PageRequest<typeof url.query.value>): Promise<PageResult<ReturnRequestListItem>> {
    const apiQuery: { status?: ReturnRequestStatus; kind?: ReturnRequestKind; after?: string; perPage?: number } = {};
    if (query.status !== "all") {
      apiQuery.status = query.status;
    }
    if (query.kind !== "all") {
      apiQuery.kind = query.kind;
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
      return { error: failureMessage(result.response.status), forbidden: result.response.status === 403, status: result.response.status };
    } catch {
      return { error: "Nie udało się pobrać zgłoszeń. Sprawdź połączenie z API." };
    }
  }

  const pager = useCursorPager(fetchPage, url.query, url.pager);

  const status = computed(() => url.query.value.status);
  const kind = computed(() => url.query.value.kind);
  /** A filter other than the queue of all kinds is set: „Wyczyść filtry” shows. */
  const filtered = computed(() => status.value !== DEFAULT_STATUS || kind.value !== "all");

  /** The filters of „Eksportuj CSV”: the status and the kind of the list (not „Wszystkie”), without the paging. */
  function filtersOfExport(): ExportFilters {
    const { status: selectedStatus, kind: selectedKind } = url.query.value;
    return exportFilters({ status: selectedStatus === "all" ? undefined : selectedStatus, kind: selectedKind === "all" ? undefined : selectedKind });
  }

  return {
    exportFilters: filtersOfExport,
    query: url.query,
    status,
    kind,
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
    clearFilters: () => url.clear(),
    goNext: pager.goNext,
    goPrevious: pager.goPrevious,
    retry: pager.retry,
  };
}
