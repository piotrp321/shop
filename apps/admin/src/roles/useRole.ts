import { type MaybeRefOrGetter, computed, onMounted, onUnmounted, ref, toValue, watch } from "vue";
import { getApiClient } from "@/api/client";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";
import { type ListParam, useListUrlState } from "@/composables/useListUrlState";
import { DEFAULT_PER_PAGE, MAX_SEARCH_LENGTH, PER_PAGE_OPTIONS } from "@/staff/useStaffList";
import { FORBIDDEN_MESSAGE } from "./messages";
import { type WriteOutcome, UNKNOWN_WRITE_MESSAGE, roleWriteFailure } from "./useRoles";
import type { RoleMember, RoleView } from "./types";

export const NOT_FOUND_MESSAGE = "Nie znaleźliśmy tej roli. Mogła zostać usunięta.";

const CONTROL = /[\p{Cc}\u{2028}\u{2029}]/u;

function validTerm(text: string): string | null {
  const term = text.trim();
  const length = [...term].length;
  return length >= 1 && length <= MAX_SEARCH_LENGTH && !CONTROL.test(term) ? term : null;
}

/**
 * One role with its members (`GET /roles/{id}`, `GET /roles/{id}/members`): the members' search and page size live in the
 * address like every list. Adding and removing a member reads the role and the page again, so the member count and the
 * versions are the API's.
 */
export function useRole(roleId: MaybeRefOrGetter<string>) {
  const role = ref<RoleView | null>(null);
  const loading = ref(false);
  const error = ref<string | null>(null);
  const forbidden = ref(false);
  const notFound = ref(false);
  let latest = 0;

  async function load(): Promise<void> {
    const request = ++latest;
    loading.value = true;
    try {
      const result = await getApiClient().GET("/api/v1/admin/roles/{id}", { params: { path: { id: toValue(roleId) } } });
      if (request !== latest) return;
      forbidden.value = result.response.status === 403;
      notFound.value = result.response.status === 404;
      if (result.data) {
        role.value = result.data;
        error.value = null;
      } else if (notFound.value) {
        role.value = null;
        error.value = null;
      } else {
        error.value = forbidden.value ? FORBIDDEN_MESSAGE : `Nie udało się pobrać roli (HTTP ${result.response.status}).`;
      }
    } catch {
      if (request === latest) error.value = "Nie udało się pobrać roli. Sprawdź połączenie z API.";
    } finally {
      if (request === latest) loading.value = false;
    }
  }

  const url = useListUrlState({
    q: { parse: validTerm, fallback: null } satisfies ListParam<string, null>,
    perPage: {
      parse: (raw) => PER_PAGE_OPTIONS.find((size) => String(size) === raw) ?? null,
      fallback: DEFAULT_PER_PAGE,
    } satisfies ListParam<number, number>,
  });

  async function fetchPage({ query, after, signal }: PageRequest<typeof url.query.value>): Promise<PageResult<RoleMember>> {
    const page = after === null ? 1 : Number(after);
    const apiQuery: { q?: string; page?: number; perPage?: number } = {};
    if (query.q !== null) apiQuery.q = query.q;
    if (page !== 1) apiQuery.page = page;
    if (query.perPage !== DEFAULT_PER_PAGE) apiQuery.perPage = query.perPage;
    try {
      const result = await getApiClient().GET("/api/v1/admin/roles/{id}/members", {
        params: { path: { id: toValue(roleId) }, query: apiQuery },
        signal,
      });
      if (result.data) {
        const { items, total, perPage } = result.data;
        return {
          items,
          next: page * perPage < total ? String(page + 1) : null,
          total: page === 1 ? { value: total, capped: false } : null,
        };
      }
      const status = result.response.status;
      return { error: status === 403 ? FORBIDDEN_MESSAGE : `Nie udało się pobrać członków roli (HTTP ${status}).`, forbidden: status === 403, status };
    } catch {
      return { error: "Nie udało się pobrać członków roli. Sprawdź połączenie z API." };
    }
  }

  const pager = useCursorPager(fetchPage, url.query, url.pager);

  const search = ref(url.address.value.q ?? "");
  watch(url.address, (address) => {
    search.value = address.q ?? "";
  });

  function submitSearch(): void {
    const term = validTerm(search.value);
    if (term === null && search.value.trim() !== "") return;
    if (term === url.query.value.q) {
      void pager.refresh();
      return;
    }
    url.set({ q: term });
  }

  /** Reads the role and the page of members again after a change of membership. */
  function refreshAll(): void {
    void load();
    void pager.refresh();
  }

  async function addMember(staffId: string): Promise<WriteOutcome> {
    try {
      const result = await getApiClient().POST("/api/v1/admin/roles/{id}/members", {
        params: { path: { id: toValue(roleId) } },
        body: { staffId },
      });
      if (result.response.ok) {
        refreshAll();
        return { ok: true };
      }
      return { ok: false, message: roleWriteFailure(result.response.status, "dodać pracownika do roli") };
    } catch {
      return { ok: false, message: UNKNOWN_WRITE_MESSAGE };
    }
  }

  async function removeMember(staffId: string): Promise<WriteOutcome> {
    try {
      const result = await getApiClient().DELETE("/api/v1/admin/roles/{id}/members/{staffId}", {
        params: { path: { id: toValue(roleId), staffId } },
      });
      if (result.response.ok) {
        refreshAll();
        return { ok: true };
      }
      return { ok: false, message: roleWriteFailure(result.response.status, "odebrać roli") };
    } catch {
      return { ok: false, message: UNKNOWN_WRITE_MESSAGE };
    }
  }

  watch(
    () => toValue(roleId),
    () => {
      role.value = null;
      error.value = null;
      notFound.value = false;
      void load();
    },
  );
  onMounted(() => void load());
  onUnmounted(() => {
    latest++;
  });

  const members = {
    search,
    query: url.query,
    filtered: computed(() => url.query.value.q !== null),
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
    setPerPage: (size: number) => url.set({ perPage: size }),
    submitSearch,
    clearFilters: () => {
      search.value = "";
      url.clear();
    },
    goNext: pager.goNext,
    goPrevious: pager.goPrevious,
    retry: pager.retry,
  };

  return { role, loading, error, forbidden, notFound, retry: load, members, addMember, removeMember };
}
