import { computed, type MaybeRefOrGetter, type Ref, toValue } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";
import { useListUrlState } from "@/composables/useListUrlState";

export type CustomerOrderItem = components["schemas"]["BackofficeOrderListItem"];

/** The orders of a page of the card: fewer than the default of the API, so it is always sent. */
export const PER_PAGE = 10;

export const FORBIDDEN_MESSAGE = "Nie masz dostępu do zamówień.";
export const EMPTY_MESSAGE = "Ten klient nie ma zamówień.";

function failureMessage(status: number): string {
  return status === 403 ? FORBIDDEN_MESSAGE : `Nie udało się pobrać zamówień klienta (HTTP ${status}).`;
}

/**
 * The orders of one customer, newest first (`GET /admin/orders?customerId=`: no search, no sort, no days), 10 a page, paged
 * by `useCursorPager` with the total of the first page. The page is kept like the page of a list (`useListUrlState`), so
 * that a return from an order shows the same page. Another customer starts again from the first page. Nothing is asked
 * while `enabled` is false.
 */
export function useCustomerOrders(customerId: MaybeRefOrGetter<string>, enabled: Ref<boolean>) {
  const url = useListUrlState({});
  const query = computed(() => ({ customerId: toValue(customerId), perPage: PER_PAGE }));

  async function fetchPage({ query: current, after, signal }: PageRequest<{ customerId: string; perPage: number }>): Promise<PageResult<CustomerOrderItem>> {
    const apiQuery: { customerId: string; perPage: number; after?: string } = { customerId: current.customerId, perPage: current.perPage };
    if (after) {
      apiQuery.after = after;
    }
    try {
      const result = await getApiClient().GET("/api/v1/admin/orders", { params: { query: apiQuery }, signal });
      if (result.data) {
        return { items: result.data.items, next: result.data.nextCursor, total: result.data.total };
      }
      return { error: failureMessage(result.response.status), forbidden: result.response.status === 403, status: result.response.status };
    } catch {
      return { error: "Nie udało się pobrać zamówień klienta. Sprawdź połączenie z API." };
    }
  }

  // Without orders.view the card has no such list and asks nothing: the pager never gets ready.
  const pager = useCursorPager(fetchPage, query, { ...url.pager, ready: computed(() => enabled.value && url.pager.ready.value) });

  return {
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
    goNext: pager.goNext,
    goPrevious: pager.goPrevious,
    retry: pager.retry,
  };
}
