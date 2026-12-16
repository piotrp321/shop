import { computed, onMounted, ref } from "vue";
import { getApiClient } from "@/api/client";

export const DELIVERY_OPTIONS_ERROR = "Nie udało się pobrać metod dostawy.";
export const DELIVERY_OPTIONS_LOADING = "Wczytywanie metod dostawy…";

/**
 * The delivery methods for the filter „Dostawa” of the order list, in the order of the API (the active ones first). While
 * they load and after a failure the filter is disabled and says why; the list works on. The methods are read only with
 * `enabled` (system.delivery_methods.view): without it the list has no such filter and asks nothing.
 */
export function useDeliveryOptions(enabled: () => boolean) {
  const items = ref<{ id: string; name: string; active: boolean }[]>([]);
  const error = ref<string | null>(null);
  const loading = ref(enabled());

  onMounted(async () => {
    if (!enabled()) {
      return;
    }
    try {
      const result = await getApiClient().GET("/api/v1/admin/delivery-methods");
      if (result.data) {
        items.value = result.data.items.map(({ id, name, active }) => ({ id, name, active }));
      } else {
        error.value = DELIVERY_OPTIONS_ERROR;
      }
    } catch {
      error.value = DELIVERY_OPTIONS_ERROR;
    } finally {
      loading.value = false;
    }
  });

  const nameOf = (id: string): string | null => items.value.find((method) => method.id === id)?.name ?? null;

  return { items, error, loading, nameOf, available: computed(() => error.value === null) };
}
