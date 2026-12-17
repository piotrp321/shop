import { computed, type MaybeRefOrGetter, onMounted, onUnmounted, ref, toValue, watch } from "vue";
import { getApiClient } from "@/api/client";
import { fieldMessages, problemDetail, problemType, splitViolations } from "@/api/problem";
import type { components } from "@/api/schema";
import { settleWrite, UNKNOWN_RESULT_MESSAGE } from "@/composables/formRequests";
import { noteRequired, type OrderTransition, transitionLabel } from "./format";
import type { PickedUnits } from "./usePickingPlan";

export type BackofficeOrder = components["schemas"]["BackofficeOrder"];

/** A field of one line of the list of pieces of a return or a restock, by its place in the list sent. */
export type LineField = `lines[${number}].quantity` | `lines[${number}].variantId`;

/** The fields of the windows of a change that a 422 of the API can point at: the note, the tracking number and the pieces of a line. */
export type ChangeField = "note" | "trackingNumber" | LineField;

/** The pieces of one line of the order that a return or a restock sends. */
export interface PiecesOfLine {
  variantId: string;
  quantity: number;
}

/** What the API answered about the refund a return of the given pieces would make; the amount is the API's, never the panel's. */
export type ReturnQuote =
  | { status: "quoted"; amount: number; currency: string; dueAt: string; customerNotified: boolean }
  | { status: "invalid"; fields: Partial<Record<ChangeField, string>>; message: string | null }
  | { status: "failed"; message: string };

/** How a change of the status, the completion of the refund, the change of the tracking number or the restock ended; the messages are for the staff member. */
export type OrderChange =
  | { status: "saved" }
  | { status: "invalid"; fields: Partial<Record<ChangeField, string>>; message: string | null }
  | { status: "conflict"; message: string }
  | { status: "failed"; message: string }
  // The view moved to another order while the change was in flight: its answer is not for the order shown now.
  | { status: "ignored" };

/** How adding an internal note ended (docs/features/admin-tools/spec.md, N7); `invalid` is the message at the field of the note. */
export type NoteResult =
  | { status: "saved" }
  | { status: "invalid"; message: string }
  | { status: "failed"; message: string }
  // No answer, a 5xx or an answer without the order: the note may have been added or not.
  | { status: "unknown"; message: string }
  | { status: "ignored" };

export const NOTE_LIMIT_MESSAGE = "Zamówienie ma już 500 notatek, więcej nie można dodać.";
export const NOTE_UNKNOWN_MESSAGE = `${UNKNOWN_RESULT_MESSAGE} Sprawdź oś czasu przed ponownym dodaniem.`;

export const CONFLICT_MESSAGE = "Zamówienie zostało w międzyczasie zmienione – sprawdź jego stan.";
/** A shipment refused because the stock of the warehouses no longer fits the plan it sent (docs/features/warehouses/spec.md, R6, P5). */
export const PICKING_PLAN_CHANGED_MESSAGE = "Plan kompletacji się zmienił. Wczytaliśmy aktualny plan – sprawdź go i wyślij ponownie.";
export const NO_PICKING_PLAN_MESSAGE = "Plan kompletacji nie jest wczytany. Poczekaj na niego albo odśwież zamówienie.";
const PICKING_PLAN_CHANGED = "picking-plan-changed";
export const NOT_FOUND_MESSAGE = "Nie znaleźliśmy zamówienia.";
export const FORBIDDEN_MESSAGE = "Nie masz dostępu do zamówień.";
const CHANGE_FORBIDDEN_MESSAGE = "Nie masz uprawnień do tej zmiany.";
const NOTE_REQUIRED_MESSAGE = "Podaj notatkę.";

/** A button of the order: the change of the status the API allows now. */
export interface OrderAction {
  transition: OrderTransition;
  label: string;
  noteRequired: boolean;
}

/** What differs between the two kinds of change in the messages. */
interface ChangeTexts {
  rejected: string;
  failed: string;
}

const STATUS_TEXTS: ChangeTexts = {
  rejected: "API odrzuciło zmianę statusu (HTTP 422).",
  failed: "Nie udało się zmienić statusu zamówienia",
};
const REFUND_TEXTS: ChangeTexts = {
  rejected: "API odrzuciło wykonanie zwrotu (HTTP 422).",
  failed: "Nie udało się oznaczyć zwrotu jako wykonanego",
};
const RESTOCK_TEXTS: ChangeTexts = {
  rejected: "API odrzuciło przyjęcie towaru na stan (HTTP 422).",
  failed: "Nie udało się przyjąć towaru na stan",
};
const QUOTE_REJECTED = "API odrzuciło liczby sztuk zwrotu (HTTP 422).";
const TRACKING_TEXTS: ChangeTexts = {
  rejected: "API odrzuciło zmianę numeru przesyłki (HTTP 422).",
  failed: "Nie udało się zapisać numeru przesyłki",
};

const LINE_FIELD = /^lines\[\d+\]\.(quantity|variantId)$/;

function isChangeField(path: string): boolean {
  return path === "note" || path === "trackingNumber" || LINE_FIELD.test(path);
}

/**
 * A 422 of the API: a violation of `note` goes to the note field, one of `trackingNumber` to the field of the number,
 * one of `lines[i].quantity` or `lines[i].variantId` to the field of the i-th line sent; a violation of any other path
 * (also `lines` as a whole) and the `detail` of a 422 without violations are the dialog's message.
 */
function invalidChange(body: unknown, rejected: string): { status: "invalid"; fields: Partial<Record<ChangeField, string>>; message: string | null } {
  const { fields, message } = splitViolations(body, isChangeField, rejected);
  return { status: "invalid", fields: fieldMessages(fields), message };
}

function loadFailureMessage(status: number): string {
  return status === 403 ? FORBIDDEN_MESSAGE : `Nie udało się pobrać zamówienia (HTTP ${status}).`;
}

// A note of nothing but white space, separators, control or format characters (U+200B, U+2060, BOM) says nothing:
// `trim()` knows only the white space, so the zero-width characters are named here.
const INVISIBLE_ONLY = /^[\s\p{Z}\p{Cc}\p{Cf}\p{Default_Ignorable_Code_Point}]*$/u;

function blankToNull(note: string | null): string | null {
  return note === null || INVISIBLE_ONLY.test(note) ? null : note;
}

/**
 * One order of the panel. The buttons are what the API allows the staff member now (`allowedTransitions`,
 * `canCompleteRefund`, `canChangeTrackingNumber`, `canRestockReturn`); the panel decides nothing about statuses or roles.
 *
 * `changeStatus`, `completeRefund`, `changeTrackingNumber` and `restockReturn` send the `version` of the order that is shown and put the
 * order the API answers with in its place. A shipment may carry the tracking number the staff member typed; the other
 * transitions send none. A return carries the returned pieces of each line (null: the whole order); its refund is the
 * API's, which `quoteReturn` asks for beforehand without changing anything. A 409 (the order changed, the status does not allow the change, no refund to do) reloads the
 * order, so the next attempt is based on its current state, and reports the conflict. A note is required to cancel and
 * to register a return, which the dialog checks before it sends; the API checks it again. Only one change is sent at
 * a time. The format of the tracking number is the API's to judge (a 422 at the field).
 */
export function useOrderDetail(orderId: MaybeRefOrGetter<string>) {
  const order = ref<BackofficeOrder | null>(null);
  const loading = ref(false);
  const loaded = ref(false);
  const error = ref<string | null>(null);
  const forbidden = ref(false);
  const notFound = ref(false);
  const saving = ref(false);

  // Only the newest request may change the state; an older one that finishes late is ignored.
  let latest = 0;

  const actions = computed<OrderAction[]>(() =>
    (order.value?.allowedTransitions ?? []).map((transition) => ({
      transition,
      label: transitionLabel(transition),
      noteRequired: noteRequired(transition),
    })),
  );
  const canCompleteRefund = computed(() => order.value?.canCompleteRefund ?? false);
  const canChangeTrackingNumber = computed(() => order.value?.canChangeTrackingNumber ?? false);
  const canRestockReturn = computed(() => order.value?.canRestockReturn ?? false);

  async function load(): Promise<void> {
    const request = ++latest;
    loading.value = true;
    try {
      const result = await getApiClient().GET("/api/v1/admin/orders/{orderId}", { params: { path: { orderId: toValue(orderId) } } });
      if (request !== latest) {
        return;
      }
      if (result.data) {
        order.value = result.data;
        loaded.value = true;
        error.value = null;
        forbidden.value = false;
        notFound.value = false;
      } else if (result.response.status === 404) {
        order.value = null;
        error.value = null;
        forbidden.value = false;
        notFound.value = true;
      } else {
        error.value = loadFailureMessage(result.response.status);
        forbidden.value = result.response.status === 403;
        notFound.value = false;
      }
    } catch {
      if (request === latest) {
        error.value = "Nie udało się pobrać zamówienia. Sprawdź połączenie z API.";
        forbidden.value = false;
        notFound.value = false;
      }
    } finally {
      if (request === latest) {
        loading.value = false;
      }
    }
  }

  function changeFailure(status: number, body: unknown, texts: ChangeTexts): OrderChange {
    switch (status) {
      case 422:
        return invalidChange(body, texts.rejected);
      case 403:
        return { status: "failed", message: CHANGE_FORBIDDEN_MESSAGE };
      case 404:
        return { status: "failed", message: NOT_FOUND_MESSAGE };
      default:
        return { status: "failed", message: `${texts.failed} (HTTP ${status}).` };
    }
  }

  /** Runs one change; `send` posts it and answers with the result of the request. */
  async function change(
    texts: ChangeTexts,
    send: (current: BackofficeOrder) => Promise<{ data?: BackofficeOrder; error?: unknown; response: { status: number } }>,
  ): Promise<OrderChange> {
    const current = order.value;
    if (current === null || saving.value) {
      return { status: "failed", message: current === null ? NOT_FOUND_MESSAGE : "Poprzednia zmiana jest jeszcze zapisywana." };
    }
    saving.value = true;
    const sentFor = toValue(orderId);
    try {
      const result = await send(current);
      if (toValue(orderId) !== sentFor) {
        return { status: "ignored" };
      }
      if (result.data) {
        // An older read must not bring back the order as it was before this change.
        latest++;
        loading.value = false;
        order.value = result.data;
        error.value = null;
        return { status: "saved" };
      }
      if (result.response.status === 409) {
        await load();
        return { status: "conflict", message: problemType(result.error) === PICKING_PLAN_CHANGED ? PICKING_PLAN_CHANGED_MESSAGE : CONFLICT_MESSAGE };
      }
      return changeFailure(result.response.status, result.error, texts);
    } catch {
      if (toValue(orderId) !== sentFor) {
        return { status: "ignored" };
      }
      return { status: "failed", message: `${texts.failed}. Sprawdź połączenie z API.` };
    } finally {
      saving.value = false;
    }
  }

  /**
   * A shipment sends the picking plan the staff member sees (`picking`, docs/features/warehouses/spec.md, R6, P5); without
   * a loaded plan it is not sent. A return sends the returned pieces (`lines`, null for the whole order). Other
   * transitions send no plan and no pieces, whatever they are given.
   */
  function changeStatus(
    transition: OrderTransition,
    note: string | null,
    trackingNumber: string | null = null,
    picking: PickedUnits[] | null = null,
    lines: PiecesOfLine[] | null = null,
  ): Promise<OrderChange> {
    const current = order.value;
    if (current !== null && !current.allowedTransitions.includes(transition)) {
      return Promise.resolve({ status: "failed", message: "Ta zmiana nie jest teraz dostępna dla tego zamówienia." });
    }
    const sent = blankToNull(note);
    if (noteRequired(transition) && sent === null) {
      return Promise.resolve({ status: "invalid", fields: { note: NOTE_REQUIRED_MESSAGE }, message: null });
    }
    if (transition === "ship" && picking === null) {
      return Promise.resolve({ status: "failed", message: NO_PICKING_PLAN_MESSAGE });
    }
    return change(STATUS_TEXTS, (shown) =>
      getApiClient().POST("/api/v1/admin/orders/{orderId}/status-changes", {
        params: { path: { orderId: shown.orderId } },
        // Only a shipment takes a number and a plan and only a return takes pieces; whatever the window sends for another transition is dropped here.
        body: {
          transition,
          version: shown.version,
          note: sent,
          trackingNumber: transition === "ship" ? blankToNull(trackingNumber) : null,
          picking: transition === "ship" ? picking : null,
          lines: transition === "return" ? lines : null,
        },
      }),
    );
  }

  /**
   * The refund a return of the given pieces of the order that is shown would make, counted by the API as the return
   * counts it. It changes nothing, so it does not take the lock of the writes; the caller drops an answer that is no
   * longer for the pieces typed.
   */
  async function quoteReturn(lines: PiecesOfLine[]): Promise<ReturnQuote> {
    const current = order.value;
    if (current === null) {
      return { status: "failed", message: NOT_FOUND_MESSAGE };
    }
    try {
      const result = await getApiClient().POST("/api/v1/admin/orders/{orderId}/return-quote", {
        params: { path: { orderId: current.orderId } },
        body: { lines },
      });
      if (result.data) {
        return { status: "quoted", amount: result.data.amount, currency: result.data.currency, dueAt: result.data.dueAt, customerNotified: result.data.customerNotified };
      }
      switch (result.response.status) {
        case 422:
          return invalidChange(result.error, QUOTE_REJECTED);
        case 409:
          return { status: "failed", message: problemDetail(result.error) ?? CONFLICT_MESSAGE };
        case 403:
          return { status: "failed", message: CHANGE_FORBIDDEN_MESSAGE };
        case 404:
          return { status: "failed", message: NOT_FOUND_MESSAGE };
        default:
          return { status: "failed", message: `Nie udało się policzyć kwoty zwrotu (HTTP ${result.response.status}).` };
      }
    } catch {
      return { status: "failed", message: "Nie udało się policzyć kwoty zwrotu. Sprawdź połączenie z API." };
    }
  }

  /** Adds, replaces or (blank) removes the tracking number of the shipped or delivered order that is shown. */
  function changeTrackingNumber(trackingNumber: string | null): Promise<OrderChange> {
    if (order.value !== null && !order.value.canChangeTrackingNumber) {
      return Promise.resolve({ status: "failed", message: "Ta zmiana nie jest teraz dostępna dla tego zamówienia." });
    }
    const sent = blankToNull(trackingNumber);
    return change(TRACKING_TEXTS, (shown) =>
      getApiClient().PUT("/api/v1/admin/orders/{orderId}/tracking-number", {
        params: { path: { orderId: shown.orderId } },
        body: { trackingNumber: sent, version: shown.version },
      }),
    );
  }

  /** Marks a refund to do of the order that is shown as made: the one of the return `returnId`, or with null the one of the cancellation. */
  function completeRefund(returnId: string | null, note: string | null): Promise<OrderChange> {
    if (order.value !== null && !order.value.canCompleteRefund) {
      return Promise.resolve({ status: "failed", message: "Ta zmiana nie jest teraz dostępna dla tego zamówienia." });
    }
    const sent = blankToNull(note);
    return change(REFUND_TEXTS, (shown) =>
      getApiClient().POST("/api/v1/admin/orders/{orderId}/refund-completion", {
        params: { path: { orderId: shown.orderId } },
        body: { returnId, version: shown.version, note: sent },
      }),
    );
  }

  /** Puts the pieces fit for sale of the return `returnId` of the order that is shown back on the stock of the chosen warehouse (P4). */
  function restockReturn(returnId: string, lines: PiecesOfLine[], note: string | null, warehouseId: string): Promise<OrderChange> {
    if (order.value !== null && !order.value.canRestockReturn) {
      return Promise.resolve({ status: "failed", message: "Ta zmiana nie jest teraz dostępna dla tego zamówienia." });
    }
    const sent = blankToNull(note);
    return change(RESTOCK_TEXTS, (shown) =>
      getApiClient().POST("/api/v1/admin/orders/{orderId}/return-restock", {
        params: { path: { orderId: shown.orderId } },
        body: { returnId, version: shown.version, warehouseId, note: sent, lines },
      }),
    );
  }

  /**
   * Adds an internal note to the order that is shown. A note is no change of the order (its version stays), so it is
   * sent without the version; a 409 is the limit of the notes, not a stale view. It shares the one lock of the writes
   * of the view (`saving`) with the changes of the order, so an answer of one never replaces the newer timeline of the
   * other. The order of the answer replaces the one shown unless a newer version is shown already (a read finished
   * meanwhile): then the order is read again, so the timeline has the note and the status stays new.
   */
  async function addNote(text: string): Promise<NoteResult> {
    const current = order.value;
    if (current === null || saving.value) {
      return { status: "failed", message: current === null ? NOT_FOUND_MESSAGE : "Poprzednia zmiana jest jeszcze zapisywana." };
    }
    saving.value = true;
    const sentFor = toValue(orderId);
    try {
      const verdict = await settleWrite(
        getApiClient().POST("/api/v1/admin/orders/{orderId}/notes", { params: { path: { orderId: current.orderId } }, body: { text } }),
      );
      if (toValue(orderId) !== sentFor) {
        return { status: "ignored" };
      }
      if (verdict.kind === "success") {
        if (order.value !== null && verdict.data.version < order.value.version) {
          await load();
        } else {
          latest++;
          loading.value = false;
          order.value = verdict.data;
          error.value = null;
        }
        return { status: "saved" };
      }
      if (verdict.kind === "unknown") {
        return { status: "unknown", message: NOTE_UNKNOWN_MESSAGE };
      }
      switch (verdict.status) {
        case 422: {
          const { fields, message } = splitViolations(verdict.body, (path) => path === "text", "API odrzuciło notatkę (HTTP 422).");
          const atField = fieldMessages(fields).text;
          return atField !== undefined ? { status: "invalid", message: atField } : { status: "failed", message: message ?? "API odrzuciło notatkę (HTTP 422)." };
        }
        case 409:
          return { status: "failed", message: problemDetail(verdict.body) ?? NOTE_LIMIT_MESSAGE };
        case 403:
          return { status: "failed", message: CHANGE_FORBIDDEN_MESSAGE };
        case 404:
          return { status: "failed", message: NOT_FOUND_MESSAGE };
        default:
          return { status: "failed", message: `Nie udało się dodać notatki (HTTP ${verdict.status}).` };
      }
    } finally {
      saving.value = false;
    }
  }

  watch(
    () => toValue(orderId),
    () => {
      order.value = null;
      loaded.value = false;
      void load();
    },
  );

  onMounted(() => {
    void load();
  });

  onUnmounted(() => {
    latest++;
  });

  return {
    order,
    loading,
    loaded,
    error,
    forbidden,
    notFound,
    notFoundMessage: NOT_FOUND_MESSAGE,
    saving,
    actions,
    canCompleteRefund,
    canChangeTrackingNumber,
    canRestockReturn,
    retry: load,
    changeStatus,
    quoteReturn,
    completeRefund,
    changeTrackingNumber,
    restockReturn,
    addNote,
  };
}
