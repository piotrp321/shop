import { computed, type MaybeRefOrGetter, onUnmounted, ref, toValue, watch } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { mayBePaid } from "@/payment-refunds/format";

export type OrderPayment = components["schemas"]["OrderPayment"];

const FORBIDDEN_MESSAGE = "Nie masz dostępu do płatności zamówień.";

/**
 * The payments of an order (docs/features/payment/spec.md, „Zwroty płatności w panelu”), newest first, with the mark of
 * a refund of Payment. They are read once the order is shown and again with each new `version` of the order (a change
 * of the panel, a reload after a conflict), since a cancel may mark a payment to refund; a late answer for an older read
 * or another order is ignored.
 *
 * `mayHaveBeenPaid` is true while the payments are not known (loading, failed) or when one of them is in progress or
 * paid: the window cancelling a new order then warns that the money may have to be returned.
 */
export function useOrderPayments(orderId: MaybeRefOrGetter<string>, version: MaybeRefOrGetter<number | null>) {
  const payments = ref<OrderPayment[] | null>(null);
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
      const result = await getApiClient().GET("/api/v1/admin/orders/{orderId}/payments", { params: { path: { orderId: toValue(orderId) } } });
      if (request !== latest) {
        return;
      }
      if (result.data) {
        payments.value = result.data.items;
      } else {
        const status = result.response.status;
        payments.value = null;
        forbidden.value = status === 403;
        error.value = status === 403 ? FORBIDDEN_MESSAGE : `Nie udało się pobrać płatności (HTTP ${status}).`;
      }
    } catch {
      if (request === latest) {
        payments.value = null;
        error.value = "Nie udało się pobrać płatności. Sprawdź połączenie z API.";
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
        // No order shown (another one loads, or it failed): what was read is about the one before.
        latest++;
        payments.value = null;
        loading.value = false;
        error.value = null;
        forbidden.value = false;
        return;
      }
      if (previous === undefined || previous[0] !== toValue(orderId)) {
        payments.value = null;
      }
      void load();
    },
    { immediate: true },
  );

  onUnmounted(() => {
    latest++;
  });

  const mayHaveBeenPaid = computed(() => payments.value === null || payments.value.some((payment) => mayBePaid(payment.status)));

  return { payments, loading, error, forbidden, mayHaveBeenPaid, retry: load };
}
