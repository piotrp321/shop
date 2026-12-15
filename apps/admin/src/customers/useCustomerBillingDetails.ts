import { type MaybeRefOrGetter, onUnmounted, ref, toValue, watch } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";

export type CustomerBillingDetails = components["schemas"]["BillingDetailsResponse"];

const FORBIDDEN_MESSAGE = "Nie masz dostępu do danych do faktury.";

/**
 * The remembered billing details of a customer (`GET /admin/customers/{id}/billing-details`): the ones its next order
 * would take. A 404 is no error: the account has none (`details` stays null, `loaded` true). Nothing is asked while
 * `enabled` is false (a role without access to the invoices). Another customer starts again; a late answer for an older
 * read is ignored.
 */
export function useCustomerBillingDetails(customerId: MaybeRefOrGetter<string>, enabled: MaybeRefOrGetter<boolean>) {
  const details = ref<CustomerBillingDetails | null>(null);
  const loaded = ref(false);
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
      const result = await getApiClient().GET("/api/v1/admin/customers/{customerId}/billing-details", { params: { path: { customerId: toValue(customerId) } } });
      if (request !== latest) {
        return;
      }
      const status = result.response.status;
      if (result.data || status === 404) {
        details.value = result.data ?? null;
        loaded.value = true;
      } else {
        forbidden.value = status === 403;
        error.value = status === 403 ? FORBIDDEN_MESSAGE : `Nie udało się pobrać danych do faktury (HTTP ${status}).`;
      }
    } catch {
      if (request === latest) {
        error.value = "Nie udało się pobrać danych do faktury. Sprawdź połączenie z API.";
      }
    } finally {
      if (request === latest) {
        loading.value = false;
      }
    }
  }

  watch(
    () => (toValue(enabled) ? toValue(customerId) : null),
    (id) => {
      latest++;
      details.value = null;
      loaded.value = false;
      loading.value = false;
      if (id !== null) {
        void load();
      }
    },
    { immediate: true },
  );

  onUnmounted(() => {
    latest++;
  });

  return { details, loaded, loading, error, forbidden, retry: load };
}
