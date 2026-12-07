import { ref } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";

export type Warehouse = components["schemas"]["WarehouseResponse"];

/** How a warehouse is named in a field, an option and a toast: its code, then its name. */
export function warehouseLabel(warehouse: Pick<Warehouse, "code" | "name">): string {
  return `${warehouse.code} — ${warehouse.name}`;
}

/**
 * Every warehouse (at most 500) by priority, then by code, as `GET /api/v1/admin/warehouses` sends them
 * (docs/features/warehouses/spec.md, P1, P2, P4). `load` asks again each time (a dialog opens with the current list);
 * an answer that arrives after a newer `load` is ignored. A failure keeps no list and an error to show with `load` as
 * the retry.
 */
export function useWarehouses() {
  const items = ref<Warehouse[]>([]);
  const loading = ref(false);
  const loaded = ref(false);
  const error = ref<string | null>(null);
  let latest = 0;

  async function load(): Promise<void> {
    const request = ++latest;
    loading.value = true;
    error.value = null;
    try {
      const result = await getApiClient().GET("/api/v1/admin/warehouses");
      if (request !== latest) {
        return;
      }
      if (result.data) {
        items.value = result.data.items;
        loaded.value = true;
      } else {
        items.value = [];
        loaded.value = false;
        error.value = `Nie udało się pobrać magazynów (HTTP ${result.response.status}).`;
      }
    } catch {
      if (request === latest) {
        items.value = [];
        loaded.value = false;
        error.value = "Nie udało się pobrać magazynów. Sprawdź połączenie.";
      }
    } finally {
      if (request === latest) {
        loading.value = false;
      }
    }
  }

  return { items, loading, loaded, error, load };
}
