import { ref } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";

export type VariantWarehouseStock = components["schemas"]["VariantWarehouseStockResponse"];

function failureMessage(status: number): string {
  return status === 404 ? "Ten wariant już nie istnieje." : `Nie udało się pobrać stanów magazynów (HTTP ${status}).`;
}

/**
 * The units of one product variant in each warehouse that has a row of it (docs/features/warehouses/spec.md, S5), by
 * priority, then by code, as `GET /api/v1/admin/variants/{variantId}/stock/warehouses` sends them; a warehouse that is
 * not listed holds 0 units of the variant. `open` forgets the previous variant and reads this one, `reload` (also the retry) reads
 * the open variant again. An answer that arrives after another variant was opened, or after `close`, is ignored.
 */
export function useVariantWarehouseStock() {
  const variantId = ref<string | null>(null);
  const items = ref<VariantWarehouseStock[]>([]);
  const loading = ref(false);
  const loaded = ref(false);
  const error = ref<string | null>(null);
  let latest = 0;

  async function load(): Promise<void> {
    const id = variantId.value;
    if (id === null) {
      return;
    }
    const request = ++latest;
    loading.value = true;
    error.value = null;
    try {
      const result = await getApiClient().GET("/api/v1/admin/variants/{variantId}/stock/warehouses", { params: { path: { variantId: id } } });
      if (request !== latest) {
        return;
      }
      if (result.data) {
        items.value = result.data.items;
        loaded.value = true;
      } else {
        items.value = [];
        loaded.value = false;
        error.value = failureMessage(result.response.status);
      }
    } catch {
      if (request === latest) {
        items.value = [];
        loaded.value = false;
        error.value = "Nie udało się pobrać stanów magazynów. Sprawdź połączenie z API.";
      }
    } finally {
      if (request === latest) {
        loading.value = false;
      }
    }
  }

  function reset(id: string | null): void {
    latest++;
    variantId.value = id;
    items.value = [];
    loading.value = false;
    loaded.value = false;
    error.value = null;
  }

  function open(id: string): Promise<void> {
    reset(id);
    return load();
  }

  function close(): void {
    reset(null);
  }

  /** The units of the variant in a warehouse: 0 for a warehouse without a row; null while the list is not loaded. */
  function physicalIn(warehouseId: string): number | null {
    return loaded.value ? (items.value.find((item) => item.warehouseId === warehouseId)?.physical ?? 0) : null;
  }

  return { variantId, items, loading, loaded, error, open, close, reload: load, physicalIn };
}
