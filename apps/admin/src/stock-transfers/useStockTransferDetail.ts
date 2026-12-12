import { type MaybeRefOrGetter, onMounted, onUnmounted, ref, toValue, watch } from "vue";
import { getApiClient } from "@/api/client";
import { problemDetail, problemType } from "@/api/problem";
import type { components } from "@/api/schema";
import { settleWrite } from "@/composables/formRequests";

export type StockTransfer = components["schemas"]["StockTransferResponse"];
export type Transition = components["schemas"]["ChangeStockTransferStatusRequest"]["transition"];

/** A line the source warehouse cannot give, as the 409 of a dispatch lists it. */
export interface Shortage {
  variantId: string;
  sku: string;
  requested: number;
  available: number;
}

export const NOT_FOUND_MESSAGE = "Nie znaleźliśmy tego przesunięcia.";
export const FORBIDDEN_MESSAGE = "Nie masz dostępu do przesunięć międzymagazynowych.";
export const SHORTAGE_MESSAGE = "W magazynie źródłowym brakuje towaru. Nic nie zostało wydane.";
export const CONFLICT_MESSAGE = "Przesunięcie zmieniło się w międzyczasie. Ekran pokazuje jego aktualny stan.";
export const UNKNOWN_MESSAGE = "Nie wiemy, czy zmiana została zapisana. Ekran pokazuje stan odczytany ponownie; sprawdź go przed ponowieniem.";
const ACTION_FORBIDDEN_MESSAGE = "Nie masz uprawnień do zmiany przesunięć.";
const BUSY_MESSAGE = "Poprzednia zmiana jeszcze trwa.";

/** How a transition ended: `done`, a refusal with its message (and the shortages of a dispatch), or an answer that proves nothing. */
export type TransitionResult =
  | { status: "done"; transfer: StockTransfer }
  | { status: "failed"; message: string; shortages: Shortage[] }
  | { status: "unknown"; message: string }
  | { status: "ignored" };

function shortagesOf(body: unknown): Shortage[] {
  const list = typeof body === "object" && body !== null ? (body as Record<string, unknown>).shortages : undefined;
  if (!Array.isArray(list)) {
    return [];
  }
  return list.flatMap((item): Shortage[] => {
    const entry = item as Record<string, unknown>;
    return typeof entry.variantId === "string" && typeof entry.requested === "number" && typeof entry.available === "number"
      ? [{ variantId: entry.variantId, sku: typeof entry.sku === "string" ? entry.sku : "", requested: entry.requested, available: entry.available }]
      : [];
  });
}

/**
 * A stock transfer as the API has it (docs/features/stock-transfers/spec.md, A3, A4) and its transitions: `dispatch`,
 * `receive` and `cancel`, each sent with the `version` shown. Which transition a status allows, whether the source holds
 * the units and who may do it is the API's decision; the panel only offers the buttons of the status. A done transition
 * shows the transfer of the answer; a 409 (a stale version, a transition the status no longer allows) reads the transfer
 * again, except a shortage, which changed nothing and is listed for the dialog; an answer that proves nothing (no answer,
 * a 5xx) also reads it again. One transition runs at a time (`busy`); its answer after the view moved to another transfer
 * is ignored. Only the newest read may change the screen.
 */
export function useStockTransferDetail(transferId: MaybeRefOrGetter<string>) {
  const transfer = ref<StockTransfer | null>(null);
  const loading = ref(false);
  const error = ref<string | null>(null);
  const forbidden = ref(false);
  const notFound = ref(false);
  const busy = ref(false);
  let latest = 0;

  async function load(): Promise<void> {
    const request = ++latest;
    loading.value = true;
    try {
      const result = await getApiClient().GET("/api/v1/admin/stock-transfers/{id}", { params: { path: { id: toValue(transferId) } } });
      if (request !== latest) {
        return;
      }
      const status = result.response.status;
      transfer.value = result.data ?? (status === 404 ? null : transfer.value);
      notFound.value = status === 404;
      forbidden.value = status === 403;
      error.value = result.data || status === 404 ? null : status === 403 ? FORBIDDEN_MESSAGE : `Nie udało się pobrać przesunięcia (HTTP ${status}).`;
    } catch {
      if (request === latest) {
        error.value = "Nie udało się pobrać przesunięcia. Sprawdź połączenie z API.";
        forbidden.value = false;
        notFound.value = false;
      }
    } finally {
      if (request === latest) {
        loading.value = false;
      }
    }
  }

  async function change(transition: Transition): Promise<TransitionResult> {
    const current = transfer.value;
    if (current === null || busy.value) {
      return { status: "failed", message: BUSY_MESSAGE, shortages: [] };
    }
    busy.value = true;
    const sentFor = toValue(transferId);
    try {
      const verdict = await settleWrite(
        getApiClient().POST("/api/v1/admin/stock-transfers/{id}/status-changes", {
          params: { path: { id: current.transferId } },
          body: { transition, version: current.version },
        }),
      );
      if (toValue(transferId) !== sentFor) {
        return { status: "ignored" };
      }
      if (verdict.kind === "success") {
        // The answer is newer than any read in flight, which is dropped.
        latest++;
        loading.value = false;
        transfer.value = verdict.data;
        error.value = null;
        return { status: "done", transfer: verdict.data };
      }
      if (verdict.kind === "unknown") {
        await load();
        return { status: "unknown", message: UNKNOWN_MESSAGE };
      }
      if (verdict.status === 409 && problemType(verdict.body) === "transfer-shortage") {
        return { status: "failed", message: problemDetail(verdict.body) ?? SHORTAGE_MESSAGE, shortages: shortagesOf(verdict.body) };
      }
      if (verdict.status === 409 || verdict.status === 404) {
        await load();
        return { status: "failed", message: verdict.status === 404 ? NOT_FOUND_MESSAGE : (problemDetail(verdict.body) ?? CONFLICT_MESSAGE), shortages: [] };
      }
      if (verdict.status === 403) {
        return { status: "failed", message: ACTION_FORBIDDEN_MESSAGE, shortages: [] };
      }
      return { status: "failed", message: problemDetail(verdict.body) ?? `Nie udało się zmienić statusu (HTTP ${verdict.status}).`, shortages: [] };
    } finally {
      busy.value = false;
    }
  }

  watch(
    () => toValue(transferId),
    () => {
      transfer.value = null;
      error.value = null;
      notFound.value = false;
      void load();
    },
  );
  onMounted(() => void load());
  onUnmounted(() => {
    latest++;
  });

  return { transfer, loading, error, forbidden, notFound, busy, retry: load, change };
}
