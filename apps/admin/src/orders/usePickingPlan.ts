import { computed, type MaybeRefOrGetter, onUnmounted, ref, toValue, watch } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";

export type PickingPlanLine = components["schemas"]["PickingPlanLineResponse"];
export type PickedUnits = components["schemas"]["ChangeOrderStatusRequest"]["picking"] extends (infer T)[] | null | undefined ? T : never;

/**
 * The picking plan of an order before its shipment (docs/features/warehouses/spec.md, P5): which warehouses each reserved
 * line is taken from, as `GET /api/v1/admin/reservations/{orderId}/picking-plan` computes it now. It is read while
 * `active` is true (an order that may still be shipped) and again whenever the shown version of the order changes or
 * `reload` is called (after the API refused a shipment because the plan changed). `picking` is the plan in the shape a
 * shipment sends back (R6), or null while no plan is loaded; the panel sends what it shows and decides nothing about it.
 */
export function usePickingPlan(orderId: MaybeRefOrGetter<string>, active: MaybeRefOrGetter<boolean>, version: MaybeRefOrGetter<number | null>) {
  const lines = ref<PickingPlanLine[] | null>(null);
  const loading = ref(false);
  const error = ref<string | null>(null);
  let latest = 0;

  async function load(): Promise<void> {
    const request = ++latest;
    if (!toValue(active)) {
      lines.value = null;
      loading.value = false;
      error.value = null;
      return;
    }
    loading.value = true;
    error.value = null;
    try {
      const result = await getApiClient().GET("/api/v1/admin/reservations/{reservationKey}/picking-plan", {
        params: { path: { reservationKey: toValue(orderId) } },
      });
      if (request !== latest) {
        return;
      }
      if (result.data) {
        lines.value = result.data.lines;
      } else {
        lines.value = null;
        error.value =
          result.response.status === 404
            ? "Zamówienie nie ma już aktywnej rezerwacji. Odśwież zamówienie."
            : `Nie udało się pobrać planu kompletacji (HTTP ${result.response.status}).`;
      }
    } catch {
      if (request === latest) {
        lines.value = null;
        error.value = "Nie udało się pobrać planu kompletacji. Sprawdź połączenie z API.";
      }
    } finally {
      if (request === latest) {
        loading.value = false;
      }
    }
  }

  const picking = computed<PickedUnits[] | null>(() =>
    lines.value === null
      ? null
      : lines.value.flatMap((line) => line.warehouses.map((part) => ({ variantId: line.variantId, warehouseId: part.warehouseId, quantity: part.quantity }))),
  );

  watch(
    () => [toValue(orderId), toValue(active), toValue(version)] as const,
    ([id], previous) => {
      // Another order: the plan of the previous one must not stay on the screen while the new one is read.
      if (previous !== undefined && previous[0] !== id) {
        lines.value = null;
      }
      void load();
    },
    { immediate: true },
  );

  onUnmounted(() => {
    latest++;
  });

  return { lines, loading, error, picking, reload: load };
}
