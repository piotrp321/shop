import { getApiClient } from "@/api/client";
import { fieldMessages, problemDetail, problemType, splitViolations } from "@/api/problem";
import type { components } from "@/api/schema";
import type { ListedStock } from "./stockPage";

type StockState = components["schemas"]["StockStateResponse"];
type ReceiveStockRequest = components["schemas"]["ReceiveStockRequest"];
export type CorrectStockRequest = components["schemas"]["CorrectStockRequest"];

/** The fields of the receipt and correction dialogs that a 422 of the API can point at. */
export type ChangeField = "warehouseId" | "quantity" | "physical" | "reason" | "note";

/** A receipt as the dialog sends it: the warehouse the units come into, and the idempotency key of the dialog. */
export interface ReceiptInput {
  warehouseId: string;
  quantity: number;
  note: string | null;
  key: string;
}

/**
 * A correction as the dialog sends it: `physical` is the count of the chosen warehouse (not of the whole variant) and
 * `version` the version of the variant's stock the dialog showed (null: no stock record).
 */
export interface CorrectionInput {
  warehouseId: string;
  physical: number;
  reason: CorrectStockRequest["reason"];
  note: string | null;
  version: number | null;
}

/** How a receipt or a correction ended; the messages are for the staff member. */
export type StockChange =
  | { status: "saved" }
  | { status: "invalid"; fields: Partial<Record<ChangeField, string>>; message: string | null }
  | { status: "conflict"; message: string }
  | { status: "failed"; message: string };

export const CONFLICT_MESSAGE = "Stan został w międzyczasie zmieniony – odśwież";

const CHANGE_FIELDS: readonly string[] = ["warehouseId", "quantity", "physical", "reason", "note"];

/**
 * A 422 of the API: each violation goes to the field its `propertyPath` names; a violation of any other path and
 * the `detail` of a 422 without violations (the stock would exceed 1 000 000) are the dialog's message.
 */
function invalidChange(body: unknown): StockChange {
  const { fields, message } = splitViolations(body, (path) => CHANGE_FIELDS.includes(path), "API odrzuciło zmianę stanu (HTTP 422).");
  return { status: "invalid", fields: fieldMessages(fields), message };
}

/** The row's stock from the answer of the API; a variant still without a record (version null) has none. */
function rowStock(state: StockState): ListedStock | null {
  if (state.version === null || state.updatedAt === null) {
    return null;
  }
  const { physical, reserved, available, level, version, updatedAt } = state;
  return { physical, reserved, available, level, version, updatedAt };
}

function blankToNull(note: string | null): string | null {
  return note === null || note.trim() === "" ? null : note;
}

function changeFailure(status: number, body: unknown, fallback: string): StockChange {
  switch (status) {
    case 422:
      return invalidChange(body);
    case 403:
      return { status: "failed", message: "Nie masz uprawnień do zmiany stanów magazynowych." };
    case 404:
      return { status: "failed", message: "Ten wariant już nie istnieje." };
    case 409:
      return { status: "failed", message: problemDetail(body) ?? `${fallback} (HTTP ${status}).` };
    default:
      return { status: "failed", message: `Nie udało się zapisać zmiany stanu (HTTP ${status}).` };
  }
}

/** What a view does with the saved stock (the shared requests of the stock list and of the card of a product). */
export interface StockChangeHooks {
  save: (variantId: string, stock: ListedStock) => void;
}

/**
 * A receipt. `key` is the idempotency key of the dialog: the caller sends the same one when it repeats the same
 * receipt, so a retry after a lost answer adds the units once. A 409 here is a reused key; the API says so in `detail`.
 * The first request with this key may have been saved although its answer was lost, so the view reloads (`refresh`)
 * to show the row as it is now (and not to receive twice).
 */
export async function requestReceipt(
  variantId: string,
  input: ReceiptInput,
  hooks: StockChangeHooks & { refresh: () => Promise<void> },
): Promise<StockChange> {
  const body: ReceiveStockRequest = { warehouseId: input.warehouseId, quantity: input.quantity, note: blankToNull(input.note) };
  try {
    const result = await getApiClient().POST("/api/v1/admin/variants/{variantId}/stock/receipts", {
      params: { path: { variantId }, header: { "Idempotency-Key": input.key } },
      body,
    });
    if (result.data) {
      const stock = rowStock(result.data);
      if (stock) {
        hooks.save(variantId, stock);
      }
      return { status: "saved" };
    }
    if (result.response.status === 409) {
      await hooks.refresh();
      // The key of the window was used by a receipt that may be saved already (its answer was lost): say what to do (#581 F7).
      const detail = problemDetail(result.error) ?? "API odrzuciło przyjęcie";
      return { status: "failed", message: `${detail} Przyjęcie mogło już zostać zapisane: sprawdź stan w liście i otwórz okno ponownie.` };
    }
    return changeFailure(result.response.status, result.error, "API odrzuciło przyjęcie");
  } catch {
    return { status: "failed", message: "Nie udało się zapisać przyjęcia. Sprawdź połączenie z API." };
  }
}

/**
 * A correction based on the `version` the row shows (null: no stock record). The two 409s of the API are told apart by
 * their `type`: `correction-below-reserved` (less counted than is reserved) shows the `detail` of the API (in Polish,
 * with the reserved units) and keeps the row; any other 409 (`stock-modified`: the stock changed since the version
 * sent) is the Polish „reload” conflict, and the view reloads (`refresh`) so the row shows the stock as it is now.
 */
export async function requestCorrection(
  variantId: string,
  input: CorrectionInput,
  hooks: StockChangeHooks & { refresh: () => Promise<void> },
): Promise<StockChange> {
  const body: CorrectStockRequest = {
    warehouseId: input.warehouseId,
    physical: input.physical,
    reason: input.reason,
    note: blankToNull(input.note),
    version: input.version,
  };
  try {
    const result = await getApiClient().POST("/api/v1/admin/variants/{variantId}/stock/corrections", {
      params: { path: { variantId } },
      body,
    });
    if (result.data) {
      const stock = rowStock(result.data);
      if (stock) {
        hooks.save(variantId, stock);
      }
      return { status: "saved" };
    }
    if (result.response.status === 409 && problemType(result.error) !== "correction-below-reserved") {
      await hooks.refresh();
      return { status: "conflict", message: CONFLICT_MESSAGE };
    }
    return changeFailure(result.response.status, result.error, "API odrzuciło korektę");
  } catch {
    return { status: "failed", message: "Nie udało się zapisać korekty. Sprawdź połączenie z API." };
  }
}
