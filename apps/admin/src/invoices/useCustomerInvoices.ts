import { type MaybeRefOrGetter, onUnmounted, ref, toValue, watch } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";

export type CustomerInvoice = components["schemas"]["BackofficeInvoiceListItem"];

/** How many of the newest documents the card of a customer shows; the list has the rest. */
export const CUSTOMER_INVOICES_SHOWN = 5;

const FORBIDDEN_MESSAGE = "Nie masz dostępu do faktur.";

/**
 * The newest documents of a customer (`GET /admin/invoices?customerId=&perPage=5`, docs/features/invoicing/spec.md): one
 * page, no paging. Another customer starts again; a late answer for an older read or another customer is ignored.
 */
export function useCustomerInvoices(customerId: MaybeRefOrGetter<string>) {
  const invoices = ref<CustomerInvoice[] | null>(null);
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
      const result = await getApiClient().GET("/api/v1/admin/invoices", { params: { query: { customerId: toValue(customerId), perPage: CUSTOMER_INVOICES_SHOWN } } });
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
    () => toValue(customerId),
    () => {
      invoices.value = null;
      void load();
    },
    { immediate: true },
  );

  onUnmounted(() => {
    latest++;
  });

  return { invoices, loading, error, forbidden, retry: load };
}
