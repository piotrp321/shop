import { computed, ref } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { OVERLOAD_MESSAGE } from "@/composables/listOverload";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";
import { type ListParam, useListUrlState } from "@/composables/useListUrlState";
import { type ExportFilters, exportFilters } from "@/csv/csvExport";
import { type ReviewStatusFilter, STATUS_OPTIONS } from "./format";

export type ReviewItem = components["schemas"]["BackofficeReview"];
export type Decision = "approval" | "rejection";

export const FORBIDDEN_MESSAGE = "Nie masz dostępu do opinii.";
export const EMPTY_PENDING_MESSAGE = "Nie ma opinii do moderacji.";
export const EMPTY_MESSAGE = "Nie ma opinii w tym statusie.";
const CONFLICT_MESSAGE = "Ta opinia zmieniła się w międzyczasie – lista została odświeżona.";
const NOT_FOUND_MESSAGE = "Nie znaleźliśmy tej opinii – lista została odświeżona.";

/** The page sizes of the list; 25 is the default of the API, so it is not sent. */
export const PER_PAGE_OPTIONS = [10, 25, 50];
export const DEFAULT_PER_PAGE = 25;
const DEFAULT_STATUS: ReviewStatusFilter = "pending";
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

/** How a decision ended; the messages are for the staff member. */
export type DecisionResult = { status: "saved" } | { status: "conflict"; message: string } | { status: "failed"; message: string };

function failureMessage(status: number): string {
  switch (status) {
    case 403:
      return FORBIDDEN_MESSAGE;
    case 503:
      return OVERLOAD_MESSAGE;
    default:
      return `Nie udało się pobrać opinii (HTTP ${status}).`;
  }
}

/**
 * The reviews of the products for moderation (docs/features/reviews/spec.md, „Panel”): the reviews of one status (by
 * default the ones to moderate) or of all, the latest written first, in pages of 10, 25 or 50. The status and the page
 * size live in the address (`useListUrlState`: `status`, `perPage`), the paging is `useCursorPager`. `product` (the id of a
 * product, from the link „(N opinii)” of its preview) narrows the list to the reviews of that product; a value that is
 * not a UUID is skipped.
 *
 * `decide` publishes or rejects a review with the version the staff member saw and loads the current page again, so the
 * row leaves a filter it no longer belongs to. A 409 (the review changed, or the decision changes nothing) and a 404
 * also load the page again and say why: the list then shows the state of the API.
 */
export function useReviewList() {
  const url = useListUrlState({
    status: {
      parse: (raw) => STATUS_OPTIONS.find((option) => option.value === raw)?.value ?? null,
      fallback: DEFAULT_STATUS,
    } satisfies ListParam<ReviewStatusFilter, ReviewStatusFilter>,
    perPage: {
      parse: (raw) => PER_PAGE_OPTIONS.find((size) => String(size) === raw) ?? null,
      fallback: DEFAULT_PER_PAGE,
    } satisfies ListParam<number, number>,
    product: {
      parse: (raw) => (UUID.test(raw) ? raw.toLowerCase() : null),
      fallback: null,
    } satisfies ListParam<string, null>,
  });

  async function fetchPage({ query, after, signal }: PageRequest<typeof url.query.value>): Promise<PageResult<ReviewItem>> {
    const apiQuery: { status?: Exclude<ReviewStatusFilter, "all">; after?: string; perPage?: number; productId?: string } = {};
    if (query.product !== null) {
      apiQuery.productId = query.product;
    }
    if (query.status !== "all") {
      apiQuery.status = query.status;
    }
    if (query.perPage !== DEFAULT_PER_PAGE) {
      apiQuery.perPage = query.perPage;
    }
    if (after) {
      apiQuery.after = after;
    }
    try {
      const result = await getApiClient().GET("/api/v1/admin/reviews", { params: { query: apiQuery }, signal });
      if (result.data) {
        return { items: result.data.items, next: result.data.nextCursor, total: result.data.total };
      }
      return { error: failureMessage(result.response.status), forbidden: result.response.status === 403, status: result.response.status };
    } catch {
      return { error: "Nie udało się pobrać opinii. Sprawdź połączenie z API." };
    }
  }

  const pager = useCursorPager(fetchPage, url.query, url.pager);
  const saving = ref(false);
  const status = computed(() => url.query.value.status);

  function setStatus(selected: ReviewStatusFilter): void {
    url.set({ status: selected });
  }

  function setPerPage(size: number): void {
    url.set({ perPage: size });
  }

  const product = computed(() => url.query.value.product);

  /** A status other than the queue or a product is set: „Wyczyść filtry” shows. */
  const filtered = computed(() => status.value !== DEFAULT_STATUS || product.value !== null);

  function clearFilters(): void {
    url.set({ status: DEFAULT_STATUS, product: null });
  }

  function clearProduct(): void {
    url.set({ product: null });
  }

  /** The filters of „Eksportuj CSV”: the status of the list (not „Wszystkie”) and its product, without the paging. */
  function filtersOfExport(): ExportFilters {
    const { status, product } = url.query.value;
    return exportFilters({ status: status === "all" ? undefined : status, productId: product ?? undefined });
  }

  async function decide(review: ReviewItem, decision: Decision): Promise<DecisionResult> {
    if (saving.value) {
      return { status: "failed", message: "Poprzednia zmiana jest jeszcze zapisywana." };
    }
    saving.value = true;
    try {
      const path = decision === "approval" ? "/api/v1/admin/reviews/{reviewId}/approval" : "/api/v1/admin/reviews/{reviewId}/rejection";
      const result = await getApiClient().POST(path, { params: { path: { reviewId: review.id } }, body: { expectedVersion: review.version } });
      const code = result.response.status;
      if (result.response.ok) {
        await pager.refresh();
        return { status: "saved" };
      }
      switch (code) {
        case 409:
        case 404:
          await pager.refresh();
          return { status: "conflict", message: code === 409 ? CONFLICT_MESSAGE : NOT_FOUND_MESSAGE };
        case 403:
          return { status: "failed", message: "Nie masz uprawnień do moderacji opinii." };
        default:
          return { status: "failed", message: `Nie udało się zapisać decyzji (HTTP ${code}).` };
      }
    } catch {
      return { status: "failed", message: "Nie udało się zapisać decyzji. Sprawdź połączenie z API." };
    } finally {
      saving.value = false;
    }
  }

  return {
    query: url.query,
    status,
    product,
    filtered,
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
    exportFilters: filtersOfExport,
    setStatus,
    setPerPage,
    clearFilters,
    clearProduct,
    decide,
    goNext: pager.goNext,
    goPrevious: pager.goPrevious,
    retry: pager.retry,
  };
}
