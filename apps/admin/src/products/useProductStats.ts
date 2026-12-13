import { onMounted, ref } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";

type Dashboard = components["schemas"]["DashboardResponse"];

export const STATS_ERROR_MESSAGE = "Nie udało się pobrać statystyk katalogu.";

/**
 * The catalog numbers over the product list (the cards of Paces) from the dashboard of the panel, asked once when the
 * list is entered and never again for a filter or a page. It has a state of its own (`loading`, `error`) and the table
 * does not wait for it. A queue the role has no access to is null in the answer, so its card is not shown.
 */
export function useProductStats() {
  const data = ref<Dashboard | null>(null);
  const loading = ref(true);
  const error = ref<string | null>(null);

  async function load(): Promise<void> {
    loading.value = true;
    error.value = null;
    try {
      const result = await getApiClient().GET("/api/v1/admin/dashboard");
      if (result.data) {
        data.value = result.data;
      } else {
        error.value = `${STATS_ERROR_MESSAGE} (HTTP ${result.response.status}).`;
      }
    } catch {
      error.value = `${STATS_ERROR_MESSAGE} Sprawdź połączenie z API.`;
    } finally {
      loading.value = false;
    }
  }

  onMounted(() => void load());

  return { data, loading, error, retry: load };
}
