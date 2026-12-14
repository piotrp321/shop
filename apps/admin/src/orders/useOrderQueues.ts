import { onMounted, ref } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";

export type OrderQueues = components["schemas"]["OrderQueues"];

export const QUEUES_ERROR_MESSAGE = "Nie udało się pobrać liczników zamówień";

/**
 * The counts of the queues over the order list (the cards of Paces), asked once when the list is entered and never again
 * for a filter or a page. They have a state of their own (`loading`, `error`) and the table does not wait for them. A queue
 * the role does not see is null in the answer, so its card is not shown.
 */
export function useOrderQueues() {
  const data = ref<OrderQueues | null>(null);
  const loading = ref(true);
  const error = ref<string | null>(null);

  async function load(): Promise<void> {
    loading.value = true;
    error.value = null;
    try {
      const result = await getApiClient().GET("/api/v1/admin/orders/queues");
      if (result.data) {
        data.value = result.data;
      } else {
        error.value = `${QUEUES_ERROR_MESSAGE} (HTTP ${result.response.status}).`;
      }
    } catch {
      error.value = `${QUEUES_ERROR_MESSAGE}. Sprawdź połączenie z API.`;
    } finally {
      loading.value = false;
    }
  }

  onMounted(() => void load());

  return { data, loading, error, retry: load };
}
