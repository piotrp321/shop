import { computed, ref } from "vue";
import { getApiClient } from "@/api/client";
import { fieldMessages, splitViolations } from "@/api/problem";
import type { components } from "@/api/schema";
import { OVERLOAD_MESSAGE } from "@/composables/listOverload";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";
import { type ListParam, useListUrlState } from "@/composables/useListUrlState";
import { type ExportFilters, exportFilters } from "@/csv/csvExport";

export type PaymentRefundItem = components["schemas"]["PaymentRefundListItem"];
export type RefundState = "pending" | "completed";

export const FORBIDDEN_MESSAGE = "Nie masz dostępu do zwrotów płatności.";
export const EMPTY_PENDING_MESSAGE = "Nie ma zwrotów płatności do wykonania.";
export const EMPTY_COMPLETED_MESSAGE = "Nie ma jeszcze wykonanych zwrotów płatności.";
export const CONFLICT_MESSAGE = "Tego zwrotu nie trzeba już wykonywać – lista została odświeżona.";
const NOT_FOUND_MESSAGE = "Nie znaleźliśmy tej płatności – lista została odświeżona.";

/** The page sizes of the list; 25 is the default of the API, so it is not sent. */
export const PER_PAGE_OPTIONS = [10, 25, 50];
export const DEFAULT_PER_PAGE = 25;

/** How the completion of a refund ended; the messages are for the staff member. */
export type RefundCompletionResult =
  | { status: "saved" }
  | { status: "invalid"; note: string | null; message: string | null }
  | { status: "conflict"; message: string }
  | { status: "failed"; message: string };

function failureMessage(status: number): string {
  switch (status) {
    case 403:
      return FORBIDDEN_MESSAGE;
    case 503:
      return OVERLOAD_MESSAGE;
    default:
      return `Nie udało się pobrać zwrotów płatności (HTTP ${status}).`;
  }
}

/**
 * The refunds of payments (docs/features/payment/spec.md, „Zwroty płatności w panelu”): the refunds to do (`state`
 * pending, oldest first) or the ones done (completed, newest first), in pages of 10, 25 or 50. The state and the page
 * size live in the address (`useListUrlState`: `state`, `perPage`), the paging is `useCursorPager`.
 *
 * `complete` marks the refund of a payment as done with an optional note and loads the current page again, so the row
 * leaves the refunds to do. A 409 (done already, or no refund to do) and a 404 also load the page again and say why:
 * the list then shows the state of the API. The panel computes nothing.
 */
export function usePaymentRefundList() {
  const url = useListUrlState({
    state: {
      parse: (raw) => (raw === "pending" || raw === "completed" ? raw : null),
      fallback: "pending",
    } satisfies ListParam<RefundState, RefundState>,
    perPage: {
      parse: (raw) => PER_PAGE_OPTIONS.find((size) => String(size) === raw) ?? null,
      fallback: DEFAULT_PER_PAGE,
    } satisfies ListParam<number, number>,
  });

  async function fetchPage({ query, after, signal }: PageRequest<typeof url.query.value>): Promise<PageResult<PaymentRefundItem>> {
    const apiQuery: { state?: RefundState; after?: string; perPage?: number } = {};
    if (query.state !== "pending") {
      apiQuery.state = query.state;
    }
    if (query.perPage !== DEFAULT_PER_PAGE) {
      apiQuery.perPage = query.perPage;
    }
    if (after) {
      apiQuery.after = after;
    }
    try {
      const result = await getApiClient().GET("/api/v1/admin/payment-refunds", { params: { query: apiQuery }, signal });
      if (result.data) {
        return { items: result.data.items, next: result.data.nextCursor, total: result.data.total };
      }
      return { error: failureMessage(result.response.status), forbidden: result.response.status === 403, status: result.response.status };
    } catch {
      return { error: "Nie udało się pobrać zwrotów płatności. Sprawdź połączenie z API." };
    }
  }

  const pager = useCursorPager(fetchPage, url.query, url.pager);
  const saving = ref(false);

  const state = computed(() => url.query.value.state);

  function setState(selected: RefundState): void {
    url.set({ state: selected });
  }

  function setPerPage(size: number): void {
    url.set({ perPage: size });
  }

  async function complete(paymentId: string, note: string): Promise<RefundCompletionResult> {
    if (saving.value) {
      return { status: "failed", message: "Poprzednia zmiana jest jeszcze zapisywana." };
    }
    saving.value = true;
    try {
      const result = await getApiClient().POST("/api/v1/admin/payment-refunds/{paymentId}/completion", {
        params: { path: { paymentId } },
        body: { note: note.trim() === "" ? null : note },
      });
      if (result.data) {
        await pager.refresh();
        return { status: "saved" };
      }
      const status = result.response.status;
      switch (status) {
        case 409:
        case 404:
          await pager.refresh();
          return { status: "conflict", message: status === 409 ? CONFLICT_MESSAGE : NOT_FOUND_MESSAGE };
        case 422: {
          const { fields, message } = splitViolations(result.error, (path) => path === "note", "API odrzuciło wykonanie zwrotu (HTTP 422).");
          return { status: "invalid", note: fieldMessages(fields).note ?? null, message };
        }
        case 403:
          return { status: "failed", message: "Nie masz uprawnień do tej zmiany." };
        default:
          return { status: "failed", message: `Nie udało się oznaczyć zwrotu jako wykonanego (HTTP ${status}).` };
      }
    } catch {
      return { status: "failed", message: "Nie udało się oznaczyć zwrotu jako wykonanego. Sprawdź połączenie z API." };
    } finally {
      saving.value = false;
    }
  }

  /** The filters of „Eksportuj CSV”: the state of the list, without the paging. */
  function filtersOfExport(): ExportFilters {
    return exportFilters({ state: url.query.value.state });
  }

  return {
    exportFilters: filtersOfExport,
    query: url.query,
    state,
    saving,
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
    setState,
    setPerPage,
    complete,
    goNext: pager.goNext,
    goPrevious: pager.goPrevious,
    retry: pager.retry,
  };
}
