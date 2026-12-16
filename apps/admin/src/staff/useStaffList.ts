import { computed, ref, watch } from "vue";
import { getApiClient } from "@/api/client";
import type { components, operations } from "@/api/schema";
import { type SortOption, sortParam } from "@/composables/listSort";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";
import { type ListParam, useListUrlState } from "@/composables/useListUrlState";
import { FORBIDDEN_MESSAGE, KEYCLOAK_UNAVAILABLE } from "./messages";

export type StaffAccount = components["schemas"]["StaffAccountResponse"];
type StaffQuery = NonNullable<operations["listStaffAccounts"]["parameters"]["query"]>;
export type StaffStatus = NonNullable<StaffQuery["status"]>;
export type StaffTotp = NonNullable<StaffQuery["totp"]>;
export type StaffSort = NonNullable<StaffQuery["sort"]>;

export const DEFAULT_STAFF_SORT: StaffSort = "lastName";

export const STAFF_SORT_OPTIONS: readonly SortOption<StaffSort>[] = [
  { value: "lastName", label: "Nazwisko A–Ż" },
  { value: "-lastName", label: "Nazwisko Ż–A" },
  { value: "username", label: "Login A–Z" },
  { value: "-username", label: "Login Z–A" },
];

export const STATUS_FILTERS: readonly { value: StaffStatus | "all"; label: string }[] = [
  { value: "all", label: "Wszystkie" },
  { value: "active", label: "Aktywne" },
  { value: "inactive", label: "Nieaktywne" },
];

export const TOTP_FILTERS: readonly { value: StaffTotp | "all"; label: string }[] = [
  { value: "all", label: "Wszystkie" },
  { value: "configured", label: "Skonfigurowane" },
  { value: "missing", label: "Nieskonfigurowane" },
  { value: "exempt", label: "Zwolnieni z TOTP" },
];

/** The value of a filter the options have (never „all”), or null. */
export function filterValue<T extends string>(options: readonly { value: T | "all" }[], raw: string | null | undefined): T | null {
  const option = options.find((candidate) => candidate.value !== "all" && candidate.value === raw);
  return option === undefined ? null : (option.value as T);
}

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

/** The API takes a search of 1 to 100 characters once trimmed, without control characters. */
export const MAX_SEARCH_LENGTH = 100;
export const SEARCH_HINT = "Fragment loginu, imienia, nazwiska albo e-maila. Enter wyszukuje.";
export const EMPTY_MESSAGE = "Nie ma kont pracowników.";

/** The page sizes of the list; 25 is the default of the API, so it is not sent. */
export const PER_PAGE_OPTIONS = [10, 25, 50];
export const DEFAULT_PER_PAGE = 25;

/** Control characters, and the line and paragraph separators, which the API refuses in a search. */
const CONTROL = /[\p{Cc}\u{2028}\u{2029}]/u;

/** The trimmed term when the API takes it as a search, otherwise null. */
function validTerm(text: string): string | null {
  const term = text.trim();
  const length = [...term].length;
  return length >= 1 && length <= MAX_SEARCH_LENGTH && !CONTROL.test(term) ? term : null;
}

function failureMessage(status: number): string {
  switch (status) {
    case 403:
      return FORBIDDEN_MESSAGE;
    case 400:
      return `Nieprawidłowe parametry wyszukiwania albo filtry (HTTP ${status}).`;
    case 503:
      return KEYCLOAK_UNAVAILABLE;
    default:
      return `Nie udało się pobrać pracowników (HTTP ${status}).`;
  }
}

/**
 * The list of the staff accounts (docs/features/admin-totp/spec.md, T8; docs/features/staff-admin/spec.md, „Panel”): a
 * search (a fragment of the login, the names or the e-mail, applied with Enter), the filters by role, status and TOTP, the
 * order and a page size in the address (`q`, `roleId`, `status`, `totp`, `sort`, `perPage`), the paging by `useCursorPager`.
 * The API pages by number, so the cursor of a page is its number; the total comes with every page and the pager keeps
 * the one of the first.
 */
export function useStaffList() {
  const url = useListUrlState({
    q: { parse: validTerm, fallback: null } satisfies ListParam<string, null>,
    roleId: { parse: (raw) => (UUID.test(raw) ? raw : null), fallback: null } satisfies ListParam<string, null>,
    status: { parse: (raw) => filterValue(STATUS_FILTERS, raw), fallback: null } satisfies ListParam<StaffStatus, null>,
    totp: { parse: (raw) => filterValue(TOTP_FILTERS, raw), fallback: null } satisfies ListParam<StaffTotp, null>,
    sort: sortParam(STAFF_SORT_OPTIONS, DEFAULT_STAFF_SORT),
    perPage: {
      parse: (raw) => PER_PAGE_OPTIONS.find((size) => String(size) === raw) ?? null,
      fallback: DEFAULT_PER_PAGE,
    } satisfies ListParam<number, number>,
  });

  async function fetchPage({ query, after, signal }: PageRequest<typeof url.query.value>): Promise<PageResult<StaffAccount>> {
    const page = after === null ? 1 : Number(after);
    const apiQuery: StaffQuery = {};
    if (query.q !== null) {
      apiQuery.q = query.q;
    }
    if (query.roleId !== null) {
      apiQuery.roleId = query.roleId;
    }
    if (query.status !== null) {
      apiQuery.status = query.status;
    }
    if (query.totp !== null) {
      apiQuery.totp = query.totp;
    }
    if (query.sort !== DEFAULT_STAFF_SORT) {
      apiQuery.sort = query.sort;
    }
    if (page !== 1) {
      apiQuery.page = page;
    }
    if (query.perPage !== DEFAULT_PER_PAGE) {
      apiQuery.perPage = query.perPage;
    }
    try {
      const result = await getApiClient().GET("/api/v1/admin/staff", { params: { query: apiQuery }, signal });
      if (result.data) {
        const { items, total, perPage } = result.data;
        return {
          items,
          next: page * perPage < total ? String(page + 1) : null,
          total: page === 1 ? { value: total, capped: false } : null,
        };
      }
      return { error: failureMessage(result.response.status), forbidden: result.response.status === 403, status: result.response.status };
    } catch {
      return { error: "Nie udało się pobrać pracowników. Sprawdź połączenie z API." };
    }
  }

  const pager = useCursorPager(fetchPage, url.query, url.pager);

  // What the staff member typed; it reaches the list only through `submitSearch`, or from the address.
  const search = ref(url.address.value.q ?? "");
  watch(url.address, (address) => {
    search.value = address.q ?? "";
  });

  const filtered = computed(() => {
    const query = url.query.value;
    return query.q !== null || query.roleId !== null || query.status !== null || query.totp !== null;
  });

  /** Searches for what is typed (Enter); blank shows every account, the same term loads the list again. */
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

  function selectRole(roleId: string | null): void {
    url.set({ roleId });
  }

  function selectStatus(status: StaffStatus | null): void {
    url.set({ status });
  }

  function selectTotp(totp: StaffTotp | null): void {
    url.set({ totp });
  }

  function setSort(sort: string): void {
    url.set({ sort: STAFF_SORT_OPTIONS.find((option) => option.value === sort)?.value ?? DEFAULT_STAFF_SORT });
  }

  function setPerPage(size: number): void {
    url.set({ perPage: size });
  }

  function clearFilters(): void {
    search.value = "";
    url.clear();
  }

  return {
    search,
    query: url.query,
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
    setPerPage,
    selectRole,
    selectStatus,
    selectTotp,
    setSort,
    submitSearch,
    clearFilters,
    goNext: pager.goNext,
    goPrevious: pager.goPrevious,
    retry: pager.retry,
    refresh: pager.refresh,
  };
}
