import { type MaybeRefOrGetter, onUnmounted, ref, toValue, watch } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";

export type CustomerReturnRequest = components["schemas"]["BackofficeReturnRequestListItem"];

/** How many of the newest requests the card of a customer shows; the list of the requests has the rest. */
export const CUSTOMER_REQUESTS_SHOWN = 5;

const FORBIDDEN_MESSAGE = "Nie masz dostępu do zgłoszeń.";

/**
 * The newest return and complaint requests of a customer, of every status (`GET /admin/return-requests?customerId=
 * &perPage=5`, docs/features/post-sale/spec.md): one page, no paging. Another customer starts again; a late answer for an
 * older read is ignored.
 */
export function useCustomerReturnRequests(customerId: MaybeRefOrGetter<string>) {
  const requests = ref<CustomerReturnRequest[] | null>(null);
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
      const result = await getApiClient().GET("/api/v1/admin/return-requests", { params: { query: { customerId: toValue(customerId), perPage: CUSTOMER_REQUESTS_SHOWN } } });
      if (request !== latest) {
        return;
      }
      if (result.data) {
        requests.value = result.data.items;
      } else {
        const status = result.response.status;
        requests.value = null;
        forbidden.value = status === 403;
        error.value = status === 403 ? FORBIDDEN_MESSAGE : `Nie udało się pobrać zgłoszeń (HTTP ${status}).`;
      }
    } catch {
      if (request === latest) {
        requests.value = null;
        error.value = "Nie udało się pobrać zgłoszeń. Sprawdź połączenie z API.";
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
      requests.value = null;
      void load();
    },
    { immediate: true },
  );

  onUnmounted(() => {
    latest++;
  });

  return { requests, loading, error, forbidden, retry: load };
}
