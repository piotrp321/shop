import { type MaybeRefOrGetter, ref, toValue, watch } from "vue";
import { getApiClient } from "@/api/client";
import { FORBIDDEN_MESSAGE } from "./messages";
import type { AccessChange } from "./types";

export type HistorySubject = { type: "role"; id: string } | { type: "staff"; id: string };

async function fetchHistory(subject: HistorySubject, cursor: string | null) {
  const query = cursor === null ? {} : { before: cursor };
  return subject.type === "role"
    ? getApiClient().GET("/api/v1/admin/roles/{id}/history", { params: { path: { id: subject.id }, query } })
    : getApiClient().GET("/api/v1/admin/staff/{id}/history", { params: { path: { id: subject.id }, query } });
}

/**
 * The access history of a role or a staff member (newest first, keyset cursor): the first page loads when `active`
 * becomes true (the tab is opened), „Pokaż starsze” adds the next one.
 */
export function useAccessHistory(subject: MaybeRefOrGetter<HistorySubject>, active: MaybeRefOrGetter<boolean>) {
  const items = ref<AccessChange[]>([]);
  const next = ref<string | null>(null);
  const loading = ref(false);
  const loaded = ref(false);
  const error = ref<string | null>(null);
  let latest = 0;

  async function load(cursor: string | null): Promise<void> {
    const request = ++latest;
    loading.value = true;
    error.value = null;
    try {
      const result = await fetchHistory(toValue(subject), cursor);
      if (request !== latest) return;
      if (result.data) {
        items.value = cursor === null ? result.data.items : [...items.value, ...result.data.items];
        next.value = result.data.nextCursor ?? null;
        loaded.value = true;
      } else {
        const status = result.response.status;
        error.value = status === 403 ? FORBIDDEN_MESSAGE : `Nie udało się pobrać historii zmian (HTTP ${status}).`;
      }
    } catch {
      if (request === latest) error.value = "Nie udało się pobrać historii zmian. Sprawdź połączenie z API.";
    } finally {
      if (request === latest) loading.value = false;
    }
  }

  function reset(): void {
    latest++;
    items.value = [];
    next.value = null;
    loaded.value = false;
    loading.value = false;
    error.value = null;
  }

  watch(
    [() => toValue(active), () => JSON.stringify(toValue(subject))],
    ([isActive, key], previous) => {
      if (previous !== undefined && previous[1] !== key) reset();
      if (isActive && !loaded.value && !loading.value) void load(null);
    },
    { immediate: true },
  );

  return {
    items,
    loading,
    loaded,
    error,
    hasMore: () => next.value !== null,
    more: () => (next.value === null ? Promise.resolve() : load(next.value)),
    /** Reads the first page again (after a change made on the same screen). */
    refresh: () => (loaded.value ? load(null) : Promise.resolve()),
    retry: () => load(loaded.value ? next.value : null),
  };
}
