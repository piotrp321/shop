import { computed, onBeforeUnmount, onMounted, ref } from "vue";
import { getApiClient } from "@/api/client";
import { problemDetail, splitViolations } from "@/api/problem";
import type { components } from "@/api/schema";
import { useFormSafety } from "@/composables/useFormSafety";
import { parseCount } from "@/inventory/parseCount";
import type { StockRow } from "@/inventory/stockPage";
import { useWarehouses } from "@/inventory/warehouses";
import type { VariantWarehouseStock } from "@/inventory/useVariantWarehouseStock";

export type StockTransferView = components["schemas"]["StockTransferResponse"];
type Body = components["schemas"]["CreateStockTransferRequest"];

/** A line of the draft: the variant as the stock list named it and the typed number of units. */
export interface DraftLine {
  variantId: string;
  productName: string;
  label: string;
  sku: string;
  quantity: string;
}

export interface StockTransferDraft {
  sourceWarehouseId: string | null;
  destinationWarehouseId: string | null;
  note: string;
  lines: DraftLine[];
}

/** The units of a variant in the warehouses, read when the variant is added: loading, the list, or the failure. */
export type VariantStock = { state: "loading" } | { state: "loaded"; items: VariantWarehouseStock[] } | { state: "error" };

/** What a line says about the units of its variant in the source warehouse. */
export type SourceStock = { state: "noSource" } | { state: "loading" } | { state: "error" } | { state: "loaded"; physical: number };

export interface StockTransferFormOptions {
  /** After the API confirmed the creation: the view says so and opens the transfer. */
  onSaved: (transfer: StockTransferView) => void;
  /** The answer of an earlier save the staff member gave up on turned out to be a success. */
  onLateSaved?: (message: string) => void;
}

export type ActionResult = "success" | "failure" | null;

export const QUANTITY_MISSING_MESSAGE = "Podaj liczbę sztuk.";
const SOURCE_MISSING_MESSAGE = "Wybierz magazyn źródłowy.";
const DESTINATION_MISSING_MESSAGE = "Wybierz magazyn docelowy.";
const KEY_REUSED_MESSAGE =
  "Ten formularz został już zapisany z inną treścią. Sprawdź listę przesunięć; nowe przesunięcie utwórz w nowym formularzu.";

const FIELD_PATH = /^(sourceWarehouseId|destinationWarehouseId|note|lines(\[\d+\]\.(variantId|quantity))?)$/;

function emptyDraft(): StockTransferDraft {
  return { sourceWarehouseId: null, destinationWarehouseId: null, note: "", lines: [] };
}

/**
 * The form of a new stock transfer (docs/features/stock-transfers/spec.md, „Panel”, A1): the source and the destination
 * warehouse, the lines (variants added from the stock list with their units) and a note. Every rule of the values (two
 * different warehouses, 1 to 1000 lines, each variant once, 1 to 1 000 000 units, the note) is the API's: its 422 lands at
 * the field it names, a line's at the line (`lines[3].quantity`). The panel only checks that a number of units is a whole
 * number (`parseCount`) and that a warehouse is chosen.
 *
 * The creation carries an `Idempotency-Key` made once for the opened form and kept for every save of it, so a save repeated
 * after a lost answer creates the transfer once (the API answers 200 with it); the same key with another content is a 409.
 * The save runs through `useFormSafety` like every form of the panel: the fields are locked until the answer, and no
 * answer in 10 s, an error before the answer or a 5xx is an unknown result, never a failure.
 *
 * Each added variant reads its units per warehouse (`GET /variants/{id}/stock/warehouses`), so the line shows how many the
 * source holds; the rule of the dispatch is the API's (it checks the stock under a lock).
 */
export function useStockTransferForm(options: StockTransferFormOptions) {
  const warehouses = useWarehouses();
  const form = ref<StockTransferDraft>(emptyDraft());
  const baseline = ref(JSON.stringify(emptyDraft()));
  const error = ref<string | null>(null);
  const fieldErrors = ref<Record<string, string[]>>({});
  const stocks = ref<Record<string, VariantStock>>({});
  // The key of this opened form; every save of it sends the same one.
  const idempotencyKey = crypto.randomUUID();
  let disposed = false;

  const safety = useFormSafety<StockTransferView, Body>({
    id: () => null,
    read: async () => null,
    version: () => null,
    draftRequest: () => buildBody(form.value, null),
    servedRequest: () => null,
    adopt: () => undefined,
    onLateSuccess: (text) => options.onLateSaved?.(text),
    newObject: { unknownMessage: "Nie wiemy, czy przesunięcie zostało utworzone.", ownNote: "Możliwe, że utworzył je Twój wcześniejszy zapis." },
  });

  const busy = computed(() => safety.writing.value);
  const locked = computed(() => safety.locked.value);
  const dirty = computed(() => JSON.stringify(form.value) !== baseline.value);
  const canSave = computed(() => !busy.value && !safety.reading.value);
  const chosenIds = computed(() => form.value.lines.map((line) => line.variantId));

  onMounted(() => void warehouses.load());
  onBeforeUnmount(() => {
    disposed = true;
    safety.dispose();
  });

  function errorsAt(path: string): string[] {
    return fieldErrors.value[path] ?? [];
  }

  function addFieldError(path: string, title: string): void {
    fieldErrors.value = { ...fieldErrors.value, [path]: [...(fieldErrors.value[path] ?? []), title] };
  }

  function clearFeedback(): void {
    error.value = null;
    fieldErrors.value = {};
  }

  async function loadStock(variantId: string): Promise<void> {
    stocks.value = { ...stocks.value, [variantId]: { state: "loading" } };
    let next: VariantStock;
    try {
      const result = await getApiClient().GET("/api/v1/admin/variants/{variantId}/stock/warehouses", { params: { path: { variantId } } });
      next = result.data ? { state: "loaded", items: result.data.items } : { state: "error" };
    } catch {
      next = { state: "error" };
    }
    // A line removed meanwhile keeps no stock.
    if (!disposed && form.value.lines.some((line) => line.variantId === variantId)) {
      stocks.value = { ...stocks.value, [variantId]: next };
    }
  }

  /** The units of a line's variant in the chosen source, or why they are not known (no source yet, loading, a failure). */
  function sourceStock(variantId: string): SourceStock {
    const stock = stocks.value[variantId] ?? { state: "loading" };
    const source = form.value.sourceWarehouseId;
    if (source === null) {
      return { state: "noSource" };
    }
    if (stock.state !== "loaded") {
      return { state: stock.state };
    }
    // A warehouse that is not listed holds 0 units of the variant (the API's rule of the list).
    return { state: "loaded", physical: stock.items.find((item) => item.warehouseId === source)?.physical ?? 0 };
  }

  // The errors of the lines are tied to their positions: a change of the lines makes them point at other lines.
  function dropLineErrors(): void {
    fieldErrors.value = Object.fromEntries(Object.entries(fieldErrors.value).filter(([path]) => !path.startsWith("lines[")));
  }

  function addLine(row: StockRow): void {
    if (locked.value || chosenIds.value.includes(row.variantId)) {
      return;
    }
    form.value.lines.push({ variantId: row.variantId, productName: row.name, label: row.label, sku: row.sku, quantity: "" });
    dropLineErrors();
    void loadStock(row.variantId);
  }

  function removeLine(variantId: string): void {
    if (locked.value) {
      return;
    }
    form.value.lines = form.value.lines.filter((line) => line.variantId !== variantId);
    dropLineErrors();
    stocks.value = Object.fromEntries(Object.entries(stocks.value).filter(([id]) => id !== variantId));
  }

  function retryStock(variantId: string): void {
    void loadStock(variantId);
  }

  type Report = (path: string, title: string) => void;

  /** The request for `draft`, or null when a typed value cannot be sent; `report` gets each error at its field. */
  function buildBody(draft: StockTransferDraft, report: Report | null): Body | null {
    let valid = true;
    if (draft.sourceWarehouseId === null) {
      report?.("sourceWarehouseId", SOURCE_MISSING_MESSAGE);
      valid = false;
    }
    if (draft.destinationWarehouseId === null) {
      report?.("destinationWarehouseId", DESTINATION_MISSING_MESSAGE);
      valid = false;
    }
    const lines = draft.lines.map((line, index) => {
      const quantity = parseCount(line.quantity, QUANTITY_MISSING_MESSAGE);
      if (!quantity.ok) {
        report?.(`lines[${index}].quantity`, quantity.message);
        valid = false;
        return null;
      }
      return { variantId: line.variantId, quantity: quantity.value };
    });
    if (!valid || draft.sourceWarehouseId === null || draft.destinationWarehouseId === null) {
      return null;
    }
    return {
      sourceWarehouseId: draft.sourceWarehouseId,
      destinationWarehouseId: draft.destinationWarehouseId,
      note: draft.note.trim() === "" ? null : draft.note,
      lines: lines.filter((line) => line !== null),
    };
  }

  function failure(status: number, body: unknown): void {
    switch (status) {
      case 422: {
        const split = splitViolations(body, (path) => FIELD_PATH.test(path), `API odrzuciło dane przesunięcia (HTTP ${status}).`);
        for (const { propertyPath, title } of split.fields) {
          addFieldError(propertyPath, title);
        }
        error.value = split.message;
        break;
      }
      case 409:
        error.value = safety.withDuplicateNote(KEY_REUSED_MESSAGE);
        break;
      case 403:
        error.value = "Nie masz uprawnień do tworzenia przesunięć.";
        break;
      default:
        error.value = problemDetail(body) ?? `Nie udało się zapisać przesunięcia (HTTP ${status}).`;
    }
  }

  /** Creates the transfer through `safety.write`; null when nothing was sent or the answer is not the form's any more. */
  async function save(): Promise<ActionResult> {
    if (!canSave.value) {
      return null;
    }
    clearFeedback();
    const body = buildBody(form.value, addFieldError);
    if (body === null) {
      return "failure";
    }
    const result = await safety.write(
      () => getApiClient().POST("/api/v1/admin/stock-transfers", { params: { header: { "Idempotency-Key": idempotencyKey } }, body }),
      {
        onSuccess: (saved) => {
          // The draft is the transfer now: leaving the form asks nothing.
          baseline.value = JSON.stringify(form.value);
          options.onSaved(saved);
        },
        onRefused: failure,
      },
    );
    return result === null ? null : result === "success" ? "success" : "failure";
  }

  return {
    form,
    warehouses,
    busy,
    locked,
    safety,
    dirty,
    canSave,
    error,
    errorsAt,
    chosenIds,
    addLine,
    removeLine,
    sourceStock,
    retryStock,
    save,
  };
}
