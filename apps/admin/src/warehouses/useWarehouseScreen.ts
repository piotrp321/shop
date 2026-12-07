import { onMounted, ref } from "vue";
import { getApiClient } from "@/api/client";
import { problemDetail, splitViolations } from "@/api/problem";
import { settleWrite, UNKNOWN_RESULT_MESSAGE, type WriteOutcome } from "@/composables/formRequests";
import { useWarehouses, type Warehouse, warehouseLabel } from "@/inventory/warehouses";

export type WarehouseField = "code" | "name" | "priority";

/** Why a write was not confirmed, in words for the staff member: at the fields (422) or in the window (everything else). */
export type WarehouseProblem = { kind: "invalid"; fields: Partial<Record<WarehouseField, string[]>>; message: string | null } | { kind: "message"; message: string };

/** How a write ended. `message` of a saved one is the text of the toast. */
export type WarehouseOutcome = { status: "saved"; message: string } | { status: "problem"; problem: WarehouseProblem };

export interface WarehouseInput {
  name: string;
  priority: number;
}

const FIELDS: readonly string[] = ["code", "name", "priority"];

function refusal(status: number, body: unknown): WarehouseProblem {
  if (status === 422) {
    const split = splitViolations(body, (path) => FIELDS.includes(path), `API odrzuciło dane magazynu (HTTP ${status}).`);
    const fields: Partial<Record<WarehouseField, string[]>> = {};
    for (const { propertyPath, title } of split.fields) {
      (fields[propertyPath as WarehouseField] ??= []).push(title);
    }
    return { kind: "invalid", fields, message: split.message };
  }
  if (status === 403) {
    return { kind: "message", message: "Nie masz uprawnień do zmiany magazynów." };
  }
  if (status === 404) {
    return { kind: "message", message: problemDetail(body) ?? "Magazyn nie istnieje." };
  }
  // 409 (a taken code, a changed version) and the rest: the API's own words.
  return { kind: "message", message: problemDetail(body) ?? `Nie udało się zapisać magazynu (HTTP ${status}).` };
}

/**
 * The warehouses screen (docs/features/warehouses/spec.md, P1): the list of `useWarehouses` and its two writes. The API
 * decides every rule (the format and uniqueness of the code, the name, the range of the priority, the limit of 500, the
 * version); a write answers with its outcome and never throws. A confirmed write, a refusal that says the list is stale
 * (409, 404) and a write of unknown result (no answer, a 5xx) reload the list. One write runs at a time (`busy`).
 */
export function useWarehouseScreen() {
  const list = useWarehouses();
  const busy = ref(false);

  onMounted(() => void list.load());

  async function write(send: () => Promise<WriteOutcome<Warehouse>>, saved: (warehouse: Warehouse) => string): Promise<WarehouseOutcome> {
    if (busy.value) {
      return { status: "problem", problem: { kind: "message", message: "Poprzedni zapis jeszcze trwa. Spróbuj za chwilę." } };
    }
    busy.value = true;
    try {
      const verdict = await settleWrite(send());
      if (verdict.kind === "success") {
        await list.load();
        return { status: "saved", message: saved(verdict.data) };
      }
      if (verdict.kind === "unknown") {
        await list.load();
        return { status: "problem", problem: { kind: "message", message: UNKNOWN_RESULT_MESSAGE } };
      }
      if (verdict.status === 409 || verdict.status === 404) {
        await list.load();
      }
      return { status: "problem", problem: refusal(verdict.status, verdict.body) };
    } finally {
      busy.value = false;
    }
  }

  function create(input: WarehouseInput & { code: string }): Promise<WarehouseOutcome> {
    return write(
      () => getApiClient().POST("/api/v1/admin/warehouses", { body: { code: input.code, name: input.name, priority: input.priority } }),
      (warehouse) => `Dodano magazyn: ${warehouseLabel(warehouse)}`,
    );
  }

  /** Changes a warehouse on the version the list has now (after a 409 the list is reloaded, so a second save is on the new one). */
  async function revise(id: string, input: WarehouseInput): Promise<WarehouseOutcome> {
    const current = list.items.value.find((warehouse) => warehouse.warehouseId === id);
    if (current === undefined) {
      await list.load();
      return { status: "problem", problem: { kind: "message", message: "Magazyn nie istnieje." } };
    }
    return write(
      () => getApiClient().PUT("/api/v1/admin/warehouses/{id}", { params: { path: { id } }, body: { name: input.name, priority: input.priority, version: current.version } }),
      (warehouse) => `Zapisano magazyn: ${warehouseLabel(warehouse)}`,
    );
  }

  return { ...list, busy, create, revise };
}
