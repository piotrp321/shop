import { computed, ref, watch } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";
import { type ListParam, useListUrlState } from "@/composables/useListUrlState";
import { FORBIDDEN_MESSAGE, KEYCLOAK_UNAVAILABLE } from "./messages";

export type StaffAccount = components["schemas"]["StaffAccountResponse"];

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
      return `Nieprawidłowe parametry wyszukiwania (HTTP ${status}).`;
    case 503:
      return KEYCLOAK_UNAVAILABLE;
    default:
      return `Nie udało się pobrać pracowników (HTTP ${status}).`;
  }
}

/**
 * The list of the staff accounts (docs/features/admin-totp/spec.md, T8): a search (a fragment of the login, the names
 * or the e-mail, applied with Enter) and a page size in the address (`q`, `perPage`), the paging by `useCursorPager`.
 * The API pages by number, so the cursor of a page is its number; the total comes with every page and the pager keeps
 * the one of the first.
 */
export function useStaffList() {
  const url = useListUrlState({
    q: { parse: validTerm, fallback: null } satisfies ListParam<string, null>,
    perPage: {
      parse: (raw) => PER_PAGE_OPTIONS.find((size) => String(size) === raw) ?? null,
      fallback: DEFAULT_PER_PAGE,
    } satisfies ListParam<number, number>,
  });

  async function fetchPage({ query, after, signal }: PageRequest<typeof url.query.value>): Promise<PageResult<StaffAccount>> {
    const page = after === null ? 1 : Number(after);
    const apiQuery: { q?: string; page?: number; perPage?: number } = {};
    if (query.q !== null) {
      apiQuery.q = query.q;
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

  const filtered = computed(() => url.query.value.q !== null);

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
    submitSearch,
    clearFilters,
    goNext: pager.goNext,
    goPrevious: pager.goPrevious,
    retry: pager.retry,
  };
}
