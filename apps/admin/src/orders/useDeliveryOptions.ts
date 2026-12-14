import { computed, onMounted, ref } from "vue";
import { getApiClient } from "@/api/client";

export const DELIVERY_OPTIONS_ERROR = "Nie udało się pobrać metod dostawy.";

/**
 * The delivery methods for the filter „Dostawa” of the order list, in the order of the API (the active ones first). A
 * failure disables the filter and says so; the list works on.
 */
export function useDeliveryOptions() {
  const items = ref<{ id: string; name: string; active: boolean }[]>([]);
  const error = ref<string | null>(null);
  const loading = ref(true);

  onMounted(async () => {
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
