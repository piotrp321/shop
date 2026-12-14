import { computed, ref, watch } from "vue";
import { getApiClient } from "@/api/client";
import type { components, operations } from "@/api/schema";
import { type ExportFilters, exportFilters } from "@/csv/csvExport";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";
import { type SortOption, sortParam } from "@/composables/listSort";
import { type ListParam, useListUrlState } from "@/composables/useListUrlState";
import { useDayRangeFields, validDay } from "@/composables/dayRange";
import { type OrderStatus, PAYMENT_OPTIONS, type PaymentState, STATUS_OPTIONS } from "./format";
import { OVERLOAD_MESSAGE } from "@/composables/listOverload";
import { presetRange, warsawToday } from "@/reports/salesRange";

export type OrderListItem = components["schemas"]["BackofficeOrderListItem"];

/** The API takes a search of 3 to 254 characters once trimmed (an order number, a complete email or a fragment of 3 to 100). */
export const MIN_SEARCH_LENGTH = 3;
export const MAX_SEARCH_LENGTH = 254;

export const SEARCH_HINT = "Numer, e-mail albo fragment (od 3 znaków) numeru, e-maila lub nazwiska. Enter wyszukuje.";
export const SEARCH_TOO_SHORT_HINT = "Wpisz co najmniej 3 znaki, aby wyszukać.";
export const RANGE_REFUND_MESSAGE = "Zwroty do wykonania nie łączą się z zakresem dat.";

/**
 * The options of the select „Płatność”: the payment states, then the refunds to do and the overdue ones (`refund`), which
 * the API does not combine with a payment state, so one select holds both and choosing one drops the other.
 */
export type PaymentFilter = PaymentState | "refund:pending" | "refund:overdue";
export const REFUND_FILTER_OPTIONS: { label: string; value: PaymentFilter }[] = [
  { label: "Zwroty do wykonania", value: "refund:pending" },
  { label: "Zwroty po terminie", value: "refund:overdue" },
];

/** The ranges of the select „Data”: days counted from today on the Polish clock; „custom” shows the fields „Od” and „Do”. */
export const DAY_PRESETS = [
  { value: "today", label: "Dziś" },
  { value: "7d", label: "Ostatnie 7 dni" },
  { value: "30d", label: "Ostatnie 30 dni" },
  { value: "year", label: "Ten rok" },
] as const;
export type DayPreset = (typeof DAY_PRESETS)[number]["value"] | "custom" | "all";

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

export const FORBIDDEN_MESSAGE = "Nie masz dostępu do zamówień.";
export const EMPTY_MESSAGE = "Nie ma jeszcze zamówień.";

/** The page sizes of the list; 25 is the default of the API, so it is not sent. */
export const PER_PAGE_OPTIONS = [10, 25, 50];
export const DEFAULT_PER_PAGE = 25;

/** The keys of `sort` of the API; the newest first is its default, so it is not sent. */
export type OrderSort = NonNullable<NonNullable<operations["listOrders"]["parameters"]["query"]>["sort"]>;

export const DEFAULT_ORDER_SORT: OrderSort = "-placedAt";

const ORDER_SORTS: readonly SortOption<OrderSort>[] = [
  { value: "-placedAt", label: "Najnowsze" },
  { value: "placedAt", label: "Najstarsze" },
  { value: "-total", label: "Najwyższa kwota" },
  { value: "total", label: "Najniższa kwota" },
];

export const REFUND_SORT_MESSAGE = "Zwroty do wykonania są w kolejności terminu zwrotu.";
export const TOTAL_SORT_MESSAGE = "Kwoty nie da się sortować przy wyszukiwaniu.";
export const TOTAL_RANGE_SORT_MESSAGE = "Kwoty nie da się sortować przy zakresie dat.";
export const TOTAL_DELIVERY_SORT_MESSAGE = "Kwoty nie da się sortować przy filtrze dostawy.";

const byTotal = (sort: OrderSort) => sort === "-total" || sort === "total";

interface OrderQuery {
  status?: OrderStatus;
  refund?: "pending" | "overdue";
  payment?: PaymentState;
  deliveryMethodId?: string;
  q?: string;
  placedFrom?: string;
  placedTo?: string;
  sort?: OrderSort;
  after?: string;
  perPage?: number;
}

function characters(text: string): number {
  return [...text].length;
}

/** The trimmed term when the API takes it as a search (3 to 254 characters), otherwise null. `trim()` knows the no-break space and U+2028. */
function validTerm(text: string): string | null {
  const term = text.trim();
  const length = characters(term);
  return length >= MIN_SEARCH_LENGTH && length <= MAX_SEARCH_LENGTH ? term : null;
}

function failureMessage(status: number): string {
  switch (status) {
    case 403:
      return FORBIDDEN_MESSAGE;
    case 400:
      return `Nieprawidłowe parametry wyszukiwania (HTTP ${status}).`;
    case 503:
      return OVERLOAD_MESSAGE;
    default:
      return `Nie udało się pobrać zamówień (HTTP ${status}).`;
  }
}

/**
 * The order list with a status filter, one select „Płatność” for the payment state and the refunds to do, a delivery method, a search (an order number, a complete email or
 * a fragment of the number, the email or the name, from 3 characters, applied when the staff member submits it with
 * Enter), a range of days of the placement (`placedFrom`, `placedTo`: applied as soon as a day is chosen; an end before
 * the start is not applied and says why; set by a preset of the select „Data” or by hand for „Własny zakres”; not with the refunds to do, which the API refuses), an order (`sort`: by placement or by the amount, either way; not a
 * filter) and a page size (10, 25 or 50). The search, the filters, the order and the
 * page size live in the address (`useListUrlState`: `q`, `status`, `refund` (`pending` or `overdue`), `placedFrom`, `placedTo`, `sort`, `perPage`; read on entering and
 * on a change from outside, such as the menu item „Zwroty do wykonania” on the open list, the link „Inne zamówienia
 * klienta” or Back, written with `replace` when changed; only the applied search goes there, not what is being typed)
 * and the paging is `useCursorPager` (cursor stack, late answers, retry, what a failure leaves on the screen). What stays
 * here is the request to the API with its messages and the rule of the search. The panel computes nothing: it shows
 * what the API sent.
 */
export function useOrderList() {
  const url = useListUrlState({
    q: { parse: validTerm, fallback: null } satisfies ListParam<string, null>,
    status: {
      parse: (raw) => STATUS_OPTIONS.find((option) => option.value === raw)?.value ?? null,
      fallback: null,
    } satisfies ListParam<OrderStatus, null>,
    placedFrom: { parse: validDay, fallback: null } satisfies ListParam<string, null>,
    placedTo: { parse: validDay, fallback: null } satisfies ListParam<string, null>,
    // The refunds to do (`pending`) or only those past their due date (`overdue`, a subset with the same order); none by default.
    refund: {
      parse: (raw) => (raw === "pending" || raw === "overdue" ? raw : null),
      fallback: null,
    } satisfies ListParam<"pending" | "overdue", null>,
    payment: {
      parse: (raw) => PAYMENT_OPTIONS.find((option) => option.value === raw)?.value ?? null,
      fallback: null,
    } satisfies ListParam<PaymentState, null>,
    deliveryMethodId: { parse: (raw) => (UUID.test(raw) ? raw.toLowerCase() : null), fallback: null } satisfies ListParam<string, null>,
    sort: sortParam(ORDER_SORTS, DEFAULT_ORDER_SORT),
    perPage: {
      parse: (raw) => PER_PAGE_OPTIONS.find((size) => String(size) === raw) ?? null,
      fallback: DEFAULT_PER_PAGE,
    } satisfies ListParam<number, number>,
  });

  /** True while a search, a range of days or a delivery method is applied: the amount cannot be sorted then, the API refuses it (no index serves both). */
  const hasRange = (query: { placedFrom: string | null; placedTo: string | null }) => query.placedFrom !== null || query.placedTo !== null;
  const refusesTotal = (query: { q: string | null; placedFrom: string | null; placedTo: string | null; deliveryMethodId: string | null }) =>
    query.q !== null || hasRange(query) || query.deliveryMethodId !== null;

  /**
   * What of the query the API refuses together, to drop: the refunds to do take no payment state, no days and no sort
   * (their own, by due date), the amount no search, no days and no delivery method. One rule for a choice in the
   * toolbar, an address entered or changed from outside, the page and the export: what is not applied is not shown.
   */
  function incompatible(query: typeof url.query.value): Partial<typeof url.query.value> {
    const drop: Partial<typeof url.query.value> = {};
    if (query.refund !== null) {
      if (query.payment !== null) {
        drop.payment = null;
      }
      if (hasRange(query)) {
        Object.assign(drop, { placedFrom: null, placedTo: null });
      }
      if (query.sort !== DEFAULT_ORDER_SORT) {
        drop.sort = DEFAULT_ORDER_SORT;
      }
    } else if (refusesTotal(query) && byTotal(query.sort)) {
      drop.sort = DEFAULT_ORDER_SORT;
    }
    return drop;
  }

  // An address entered with values the API refuses together is corrected before the first page is asked for.
  const dropped = incompatible(url.query.value);
  if (Object.keys(dropped).length > 0) {
    url.set(dropped);
  }

  /** The order the list is in: none for the refunds to do (their own, by due date), the sort of the address otherwise. */
  const sort = computed<OrderSort | null>(() => (url.query.value.refund ? null : url.query.value.sort));

  /** Every order, each with the reason it cannot be chosen now (the refunds to do take none, the amount no search and no days). */
  const sortOptions = computed<SortOption<OrderSort>[]>(() =>
    ORDER_SORTS.map((option) => {
      if (url.query.value.refund) {
        return { ...option, disabledReason: REFUND_SORT_MESSAGE };
      }
      if (!byTotal(option.value) || !refusesTotal(url.query.value)) {
        return option;
      }
      const reason = url.query.value.q !== null ? TOTAL_SORT_MESSAGE : hasRange(url.query.value) ? TOTAL_RANGE_SORT_MESSAGE : TOTAL_DELIVERY_SORT_MESSAGE;
      return { ...option, disabledReason: reason };
    }),
  );

  /** The search, the filters and the order of the list as the API takes them, the same for a page and for the export. */
  function filterQuery(address: typeof url.query.value): OrderQuery {
    const query = { ...address, ...incompatible(address) };
    const apiQuery: OrderQuery = {};
    if (query.status !== null) {
      apiQuery.status = query.status;
    }
    if (query.refund) {
      apiQuery.refund = query.refund;
    }
    if (query.payment !== null) {
      apiQuery.payment = query.payment;
    }
    if (query.deliveryMethodId !== null) {
      apiQuery.deliveryMethodId = query.deliveryMethodId;
    }
    if (query.q !== null) {
      apiQuery.q = query.q;
    }
    if (query.placedFrom !== null) {
      apiQuery.placedFrom = query.placedFrom;
    }
    if (query.placedTo !== null) {
      apiQuery.placedTo = query.placedTo;
    }
    if (query.sort !== DEFAULT_ORDER_SORT) {
      apiQuery.sort = query.sort;
    }
    return apiQuery;
  }

  async function fetchPage({ query, after, signal }: PageRequest<typeof url.query.value>): Promise<PageResult<OrderListItem>> {
    const apiQuery = filterQuery(query);
    if (query.perPage !== DEFAULT_PER_PAGE) {
      apiQuery.perPage = query.perPage;
    }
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
      return { error: "Nie udało się pobrać zamówień. Sprawdź połączenie z API." };
    }
  }

  const pager = useCursorPager(fetchPage, url.query, url.pager);

  // What the staff member typed; it reaches the list only through `submitSearch`, or from the address.
  const search = ref(url.address.value.q ?? "");

  // The days in the fields: what was chosen, also an end before the start that is not applied (and says why).
  const days = useDayRangeFields(() => ({ from: url.query.value.placedFrom, to: url.query.value.placedTo }));
  const placedFromField = days.fromField;
  const placedToField = days.toField;

  // The address changed from outside: it is the new truth, also for what is in the fields, less what the API refuses together.
  watch(url.address, (address) => {
    const drop = incompatible(url.query.value);
    if (Object.keys(drop).length > 0) {
      url.set(drop);
    }
    search.value = address.q ?? "";
    days.sync();
    // An address without days (a tile, the menu, Back, days dropped for the refunds to do) closes an empty „Własny zakres”.
    if (url.query.value.placedFrom === null && url.query.value.placedTo === null) {
      customRange.value = false;
    }
  });

  /** Says what the field takes; while the text is 1 or 2 characters long it says that the search needs 3. */
  const searchHint = computed(() => {
    const length = characters(search.value.trim());
    return length > 0 && length < MIN_SEARCH_LENGTH ? SEARCH_TOO_SHORT_HINT : SEARCH_HINT;
  });

  const { fromDay, toDay, rangeError, dayBounds } = days;
  const rangeDisabled = computed(() => url.query.value.refund !== null);
  const rangeDisabledReason = computed(() => (url.query.value.refund !== null ? RANGE_REFUND_MESSAGE : null));

  const status = computed(() => url.query.value.status);
  const refundPending = computed(() => url.query.value.refund !== null);
  const refundOverdue = computed(() => url.query.value.refund === "overdue");
  const filtered = computed(() => url.query.value.q !== null || url.query.value.status !== null || url.query.value.refund !== null || url.query.value.payment !== null || url.query.value.deliveryMethodId !== null || hasRange(url.query.value));

  function selectStatus(selected: OrderStatus | null): void {
    url.set({ status: selected });
  }

  /** The value of the select „Płatność”: the refunds to do, the overdue ones, a payment state or none. */
  const paymentFilter = computed<PaymentFilter | null>(() => {
    const { refund, payment } = url.query.value;
    return refund !== null ? `refund:${refund}` : payment;
  });

  /**
   * A choice of „Płatność”: a payment state drops the refunds to do; a refund option drops the payment state, the days
   * and the sort, which the API does not take with it, so the toolbar, the address and the export show none of them.
   */
  function selectPayment(selected: PaymentFilter | null): void {
    if (selected === "refund:pending" || selected === "refund:overdue") {
      const query = { ...url.query.value, refund: selected === "refund:pending" ? "pending" : "overdue", payment: null } as const;
      url.set({ ...query, ...incompatible(query) });
      customRange.value = false;
      days.sync();
      return;
    }
    url.set({ payment: selected, refund: null });
  }

  // „Własny zakres” chosen while no day is set yet: the fields show before a day is in the address.
  const customRange = ref(false);

  /** The value of the select „Data”: the preset whose days the address has, an own range, or every day. */
  const dayPreset = computed<DayPreset>(() => {
    const { placedFrom, placedTo } = url.query.value;
    if (placedFrom === null && placedTo === null) {
      return customRange.value ? "custom" : "all";
    }
    const today = warsawToday();
    const preset = DAY_PRESETS.find(({ value }) => {
      const days = presetRange(value, today);
      return days.from === placedFrom && days.to === placedTo;
    });
    return customRange.value || preset === undefined ? "custom" : preset.value;
  });

  /** A choice of „Data”: a preset sets its days, „all” drops them, „custom” keeps them and shows the fields. */
  function selectDayPreset(selected: DayPreset): void {
    customRange.value = selected === "custom";
    if (selected === "custom") {
      return;
    }
    const days = selected === "all" ? { from: null, to: null } : presetRange(selected, warsawToday());
    placedFromField.value = days.from ?? "";
    placedToField.value = days.to ?? "";
    applyRange();
  }

  /** The amount cannot be sorted with a delivery method, so choosing one over it returns to the newest first. */
  function selectDelivery(selected: string | null): void {
    url.set(selected !== null && byTotal(url.query.value.sort) ? { deliveryMethodId: selected, sort: DEFAULT_ORDER_SORT } : { deliveryMethodId: selected });
  }

  /** Applies the days in the fields, unless the end is before the start; the amount cannot be sorted with days, so it returns to the newest first. */
  function applyRange(): void {
    const [from, to] = [fromDay.value, toDay.value];
    if (rangeError.value !== null) {
      return;
    }
    url.set(byTotal(url.query.value.sort) && (from !== null || to !== null) ? { placedFrom: from, placedTo: to, sort: DEFAULT_ORDER_SORT } : { placedFrom: from, placedTo: to });
  }

  /** A day chosen in „Od” (`YYYY-MM-DD`, or "" when it is cleared). */
  function setPlacedFrom(day: string): void {
    placedFromField.value = day;
    applyRange();
  }

  /** A day chosen in „Do” (`YYYY-MM-DD`, or "" when it is cleared). */
  function setPlacedTo(day: string): void {
    placedToField.value = day;
    applyRange();
  }

  function setSort(selected: string): void {
    url.set({ sort: ORDER_SORTS.find((option) => option.value === selected)?.value ?? DEFAULT_ORDER_SORT });
  }

  function setPerPage(size: number): void {
    url.set({ perPage: size });
  }

  /**
   * Searches for what is typed (Enter): the trimmed term, or all orders when it is blank; the same term loads the list
   * again. A term of 1 or 2 characters is no search: nothing changes and the hint says why.
   */
  function submitSearch(): void {
    const term = validTerm(search.value);
    if (term === null && search.value.trim() !== "") {
      return;
    }
    if (term === url.query.value.q) {
      void pager.refresh();
      return;
    }
    // The amount cannot be sorted with a search: a search applied over it returns to the newest first.
    url.set(term !== null && byTotal(url.query.value.sort) ? { q: term, sort: DEFAULT_ORDER_SORT } : { q: term });
  }

  /** Drops the search, the filters, the order and the page size: the address is `/orders` again. */
  function clearFilters(): void {
    search.value = "";
    customRange.value = false;
    placedFromField.value = "";
    placedToField.value = "";
    url.clear();
  }

  /** The filters of the export: the search, the filters and the order the list has now (docs/features/csv-transfer/spec.md, P1). */
  function filtersOfExport(): ExportFilters {
    return exportFilters(filterQuery(url.query.value));
  }

  return {
    exportFilters: filtersOfExport,
    search,
    searchHint,
    placedFromField,
    placedToField,
    placedFrom: computed(() => url.query.value.placedFrom),
    placedTo: computed(() => url.query.value.placedTo),
    rangeError,
    dayBounds,
    rangeDisabled,
    rangeDisabledReason,
    paymentFilter,
    dayPreset,
    query: url.query,
    status,
    refundPending,
    refundOverdue,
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
    selectStatus,
    selectPayment,
    selectDelivery,
    selectDayPreset,
    setPlacedFrom,
    setPlacedTo,
    setSort,
    setPerPage,
    submitSearch,
    clearFilters,
    goNext: pager.goNext,
    goPrevious: pager.goPrevious,
    retry: pager.retry,
  };
}
