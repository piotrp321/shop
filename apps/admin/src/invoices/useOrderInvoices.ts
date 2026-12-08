import { type MaybeRefOrGetter, onUnmounted, ref, toValue, watch } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";

export type OrderInvoice = components["schemas"]["BackofficeInvoiceDocument"];

const FORBIDDEN_MESSAGE = "Nie masz dostępu do faktur.";

/**
 * The documents of an order (docs/features/invoicing/spec.md, F15), as the API lists them. They are read once the order
 * is shown and again with each new `version` of the order (a return issues a correction); a late answer for an older
 * read or another order is ignored.
 */
export function useOrderInvoices(orderId: MaybeRefOrGetter<string>, version: MaybeRefOrGetter<number | null>) {
  const invoices = ref<OrderInvoice[] | null>(null);
  const loading = ref(false);
  const error = ref<string | null>(null);
  const forbidden = ref(false);

  let latest = 0;

  async function load(): Promise<void> {
    const request = ++latest;
    loading.value = true;
    error.value = null;
    forbidden.value = false;
    try {
      const result = await getApiClient().GET("/api/v1/admin/orders/{orderId}/invoices", { params: { path: { orderId: toValue(orderId) } } });
      if (request !== latest) {
        return;
      }
      if (result.data) {
        invoices.value = result.data.items;
      } else {
        const status = result.response.status;
        invoices.value = null;
        forbidden.value = status === 403;
        error.value = status === 403 ? FORBIDDEN_MESSAGE : `Nie udało się pobrać faktur (HTTP ${status}).`;
      }
    } catch {
      if (request === latest) {
        invoices.value = null;
        error.value = "Nie udało się pobrać faktur. Sprawdź połączenie z API.";
      }
    } finally {
      if (request === latest) {
        loading.value = false;
      }
    }
  }

  watch(
    () => [toValue(orderId), toValue(version)] as const,
    ([, shown], previous) => {
      if (shown === null) {
        latest++;
        invoices.value = null;
        loading.value = false;
        error.value = null;
        forbidden.value = false;
        return;
      }
      if (previous === undefined || previous[0] !== toValue(orderId)) {
        invoices.value = null;
      }
      void load();
    },
    { immediate: true },
  );

  onUnmounted(() => {
    latest++;
  });

  return { invoices, loading, error, forbidden, retry: load };
}
