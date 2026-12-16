import { onMounted, onUnmounted, ref } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { withStaleNote } from "./useDashboard";

export type SystemStatus = components["schemas"]["SystemStatusResponse"];

/**
 * Loads the state of the system when the screen opens and on „Odśwież”; there is no polling (the probes cost the API up
 * to a second each time). A refresh keeps the last data on screen; a failed one sets `error` (naming the time of the
 * data it keeps). While a request runs, another one is not sent.
 */
export function useSystemStatus() {
  const data = ref<SystemStatus | null>(null);
  const error = ref<string | null>(null);
  const loading = ref(false);
  const updatedAt = ref<Date | null>(null);
  let mounted = true;

  function withNote(message: string): string {
    return withStaleNote(message, updatedAt.value);
  }

  async function refresh(): Promise<void> {
    if (loading.value) {
      return;
    }
    loading.value = true;
    try {
      const result = await getApiClient().GET("/api/v1/admin/system");
      if (!mounted) {
        return;
      }
      if (result.data) {
        data.value = result.data;
        updatedAt.value = new Date();
        error.value = null;
      } else if (result.response.status === 403) {
        error.value = "Ten ekran jest dla administratorów.";
      } else {
        error.value = withNote(`Nie udało się pobrać stanu systemu (HTTP ${result.response.status}).`);
      }
    } catch {
      if (mounted) {
        error.value = withNote("Nie udało się pobrać stanu systemu. Sprawdź połączenie z API.");
      }
    } finally {
      if (mounted) {
        loading.value = false;
      }
    }
  }

  onMounted(() => void refresh());
  onUnmounted(() => {
    mounted = false;
  });

  return { data, error, loading, updatedAt, refresh };
}
