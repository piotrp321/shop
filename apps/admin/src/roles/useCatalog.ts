import { onMounted, onUnmounted, ref } from "vue";
import { getApiClient } from "@/api/client";
import { FORBIDDEN_MESSAGE } from "./messages";
import type { PermissionGroup } from "./types";

/** The permission catalog of the API (`GET /permissions`): the groups, labels, descriptions and requirements. */
export function useCatalog() {
  const catalog = ref<PermissionGroup[] | null>(null);
  const error = ref<string | null>(null);
  let disposed = false;

  async function load(): Promise<void> {
    error.value = null;
    try {
      const result = await getApiClient().GET("/api/v1/admin/permissions");
      if (disposed) return;
      if (result.data) {
        catalog.value = result.data.groups;
      } else {
        error.value = result.response.status === 403 ? FORBIDDEN_MESSAGE : `Nie udało się pobrać katalogu uprawnień (HTTP ${result.response.status}).`;
      }
    } catch {
      if (!disposed) error.value = "Nie udało się pobrać katalogu uprawnień. Sprawdź połączenie z API.";
    }
  }

  onMounted(() => void load());
  onUnmounted(() => {
    disposed = true;
  });

  return { catalog, error, retry: load };
}
