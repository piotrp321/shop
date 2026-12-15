import { onMounted, onUnmounted, ref } from "vue";
import { getApiClient } from "@/api/client";
import { FORBIDDEN_MESSAGE, NO_DOMINANCE_MESSAGE, OTHER_CHANGE_MESSAGE } from "./messages";
import type { RoleView } from "./types";

/** How a write of the role screens ended: `ok`, or the message its dialog shows. */
export type WriteOutcome = { ok: true } | { ok: false; message: string };

/** The message of a refused role write; `subject` names what was changed in the generic case. */
export function roleWriteFailure(status: number, subject: string): string {
  switch (status) {
    case 403:
      return NO_DOMINANCE_MESSAGE;
    case 404:
      return "Ta rola albo ten pracownik już nie istnieje.";
    case 409:
      return OTHER_CHANGE_MESSAGE;
    default:
      return `Nie udało się ${subject} (HTTP ${status}).`;
  }
}

export const UNKNOWN_WRITE_MESSAGE = "Nie udało się połączyć z API i nie wiadomo, czy zmiana się wykonała. Odśwież widok, żeby to sprawdzić.";

/** Deletes a role with the version the screen shows; the API removes its assignments too. */
export async function deleteRole(role: RoleView): Promise<WriteOutcome> {
  try {
    const result = await getApiClient().DELETE("/api/v1/admin/roles/{id}", {
      params: { path: { id: role.id }, query: { expectedVersion: role.version } },
    });
    return result.response.ok ? { ok: true } : { ok: false, message: roleWriteFailure(result.response.status, "usunąć roli") };
  } catch {
    return { ok: false, message: UNKNOWN_WRITE_MESSAGE };
  }
}

/**
 * The roles (`GET /roles`, alphabetical, without paging: a shop has tens of roles) and their deletion with the version
 * the card shows. After a deletion the list is read again, so counts and versions are the API's.
 */
export function useRoles() {
  const roles = ref<RoleView[]>([]);
  const loading = ref(false);
  const loaded = ref(false);
  const error = ref<string | null>(null);
  const forbidden = ref(false);
  let latest = 0;

  async function load(): Promise<void> {
    const request = ++latest;
    loading.value = true;
    try {
      const result = await getApiClient().GET("/api/v1/admin/roles");
      if (request !== latest) return;
      forbidden.value = result.response.status === 403;
      if (result.data) {
        roles.value = result.data.items;
        loaded.value = true;
        error.value = null;
      } else {
        error.value = forbidden.value ? FORBIDDEN_MESSAGE : `Nie udało się pobrać ról (HTTP ${result.response.status}).`;
      }
    } catch {
      if (request === latest) error.value = "Nie udało się pobrać ról. Sprawdź połączenie z API.";
    } finally {
      if (request === latest) loading.value = false;
    }
  }

  async function remove(role: RoleView): Promise<WriteOutcome> {
    const outcome = await deleteRole(role);
    if (outcome.ok) void load();
    return outcome;
  }

  onMounted(() => void load());
  onUnmounted(() => {
    latest++;
  });

  return { roles, loading, loaded, error, forbidden, retry: load, remove };
}
