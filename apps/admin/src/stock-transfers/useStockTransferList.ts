import { computed, onMounted } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";
import { type ListParam, useListUrlState } from "@/composables/useListUrlState";
import { useWarehouses } from "@/inventory/warehouses";
import { STATUS_FILTER_OPTIONS, type StockTransferStatus } from "./format";

export type StockTransferListItem = components["schemas"]["StockTransferSummaryResponse"];

export const FORBIDDEN_MESSAGE = "Nie masz dostępu do przesunięć międzymagazynowych.";
export const EMPTY_MESSAGE = "Nie ma jeszcze przesunięć międzymagazynowych.";

/** The page sizes of the list; 25 is the default of the API, so it is not sent. */
export const PER_PAGE_OPTIONS = [10, 25, 50];
export const DEFAULT_PER_PAGE = 25;

interface TransferQuery {
  status?: StockTransferStatus;
  warehouseId?: string;
  after?: string;
  perPage?: number;
}

function failureMessage(status: number): string {
  switch (status) {
    case 403:
      return FORBIDDEN_MESSAGE;
    case 400:
      return `Nieprawidłowe parametry listy (HTTP ${status}).`;
    default:
      return `Nie udało się pobrać przesunięć (HTTP ${status}).`;
  }
}

/**
 * The list of stock transfers (docs/features/stock-transfers/spec.md, „Panel”), newest first as the API sends them: a
 * filter of the status and of a warehouse (the transfers from or to it) and a page size. The filters and the page size
 * live in the address (`useListUrlState`: `status`, `warehouseId`, `perPage`); a warehouse of the address counts only
 * when it is one of the warehouses the API lists (the list waits for them). The paging is `useCursorPager` over the
 * keyset cursor of the API. The panel computes nothing: the status, the lines and the units are the API's.
 */
export function useStockTransferList() {
  const warehouses = useWarehouses();
  // The warehouses confirm the one of the address; a failure of their list confirms none (the filter is skipped).
  const warehousesSettled = computed(() => warehouses.loaded.value || warehouses.error.value !== null);

  const url = useListUrlState({
    status: {
      parse: (raw) => {
        const option = STATUS_FILTER_OPTIONS.find((candidate) => candidate.value === raw);
        return option === undefined || option.value === "all" ? null : option.value;
      },
      fallback: null,
    } satisfies ListParam<StockTransferStatus, null>,
    warehouseId: {
      parse: (raw) => raw,
      fallback: null,
      confirm: (id) => (warehousesSettled.value ? warehouses.items.value.some((warehouse) => warehouse.warehouseId === id) : undefined),
    } satisfies ListParam<string, null>,
    perPage: {
      parse: (raw) => PER_PAGE_OPTIONS.find((size) => String(size) === raw) ?? null,
      fallback: DEFAULT_PER_PAGE,
    } satisfies ListParam<number, number>,
  });

  async function fetchPage({ query, after, signal }: PageRequest<typeof url.query.value>): Promise<PageResult<StockTransferListItem>> {
    const apiQuery: TransferQuery = {};
    if (query.status !== null) {
      apiQuery.status = query.status;
    }
    if (query.warehouseId !== null) {
      apiQuery.warehouseId = query.warehouseId;
    }
    if (query.perPage !== DEFAULT_PER_PAGE) {
      apiQuery.perPage = query.perPage;
    }
    if (after) {
      apiQuery.after = after;
    }
    try {
      const result = await getApiClient().GET("/api/v1/admin/stock-transfers", { params: { query: apiQuery }, signal });
      if (result.data) {
        return { items: result.data.items, next: result.data.next };
      }
      return { error: failureMessage(result.response.status), forbidden: result.response.status === 403, status: result.response.status };
    } catch {
      return { error: "Nie udało się pobrać przesunięć. Sprawdź połączenie z API." };
    }
  }

  const pager = useCursorPager(fetchPage, url.query, url.pager);

  onMounted(() => void warehouses.load());

  const filtered = computed(() => url.query.value.status !== null || url.query.value.warehouseId !== null);

  return {
    query: url.query,
    filtered,
    warehouses: warehouses.items,
    items: pager.items,
    loading: pager.loading,
    loaded: pager.loaded,
    error: pager.error,
    forbidden: pager.forbidden,
    hasPrevious: pager.hasPrevious,
    hasNext: pager.hasNext,
    pageNumber: pager.pageNumber,
    range: pager.range,
    selectStatus: (status: StockTransferStatus | null) => url.set({ status }),
    selectWarehouse: (warehouseId: string | null) => url.set({ warehouseId }),
    setPerPage: (perPage: number) => url.set({ perPage }),
    clearFilters: () => url.clear(),
    goNext: pager.goNext,
    goPrevious: pager.goPrevious,
    retry: pager.retry,
  };
}
