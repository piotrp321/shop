import { type MaybeRefOrGetter, onMounted, onUnmounted, ref, toValue, watch } from "vue";
import { getApiClient } from "@/api/client";
import { fieldMessages, problemDetail, splitViolations } from "@/api/problem";
import type { components } from "@/api/schema";
import { settleWrite, type WriteVerdict } from "@/composables/formRequests";

export type ReturnRequest = components["schemas"]["BackofficeReturnRequest"];
export type AcceptedPieces = { variantId: string; quantity: number };

export const NOT_FOUND_MESSAGE = "Nie znaleźliśmy zgłoszenia.";
export const FORBIDDEN_MESSAGE = "Nie masz dostępu do zgłoszeń.";
const DECISION_FORBIDDEN_MESSAGE = "Nie masz uprawnień do decyzji o zgłoszeniu.";
const BUSY_MESSAGE = "Poprzednia decyzja jeszcze się zapisuje.";
export const CONFLICT_MESSAGE = "Zgłoszenie zmieniło się w międzyczasie. Karta pokazuje jego aktualny stan.";
export const ACCEPT_UNKNOWN_MESSAGE = "Nie wiemy, czy zgłoszenie zostało przyjęte. Odśwież kartę i sprawdź jego status przed ponowieniem.";
export const REJECT_UNKNOWN_MESSAGE = "Nie wiemy, czy zgłoszenie zostało odrzucone. Odśwież kartę i sprawdź jego status przed ponowieniem.";

/** How a decision ended; `invalid` carries the messages at the fields (`note`, `reason`, `lines[i].quantity`). */
export type DecisionResult =
  | { status: "saved" }
  | { status: "invalid"; fields: Record<string, string>; message: string | null }
  | { status: "conflict"; message: string }
  | { status: "failed"; message: string }
  | { status: "unknown"; message: string }
  | { status: "ignored" };

/** The refund of the pieces the staff member is about to accept, as the API computed it. */
export type DecisionQuote = { status: "quoted"; amount: number; currency: string } | { status: "invalid"; fields: Record<string, string>; message: string | null } | { status: "failed"; message: string };

function loadFailureMessage(status: number): string {
  return status === 403 ? FORBIDDEN_MESSAGE : `Nie udało się pobrać zgłoszenia (HTTP ${status}).`;
}

function refusal(status: number, body: unknown, what: string): string {
  if (status === 403) {
    return DECISION_FORBIDDEN_MESSAGE;
  }
  if (status === 404) {
    return NOT_FOUND_MESSAGE;
  }
  return problemDetail(body) ?? `Nie udało się ${what} (HTTP ${status}).`;
}

const isDecisionField = (path: string) => path === "note" || path === "reason" || /^lines\[\d+\]\.(quantity|variantId)$/.test(path);

/**
 * The card of a return or complaint request (docs/features/post-sale/spec.md, „Panel”): the request as the API sent it
 * and the decision on it. Whether the staff member may decide is `canDecide` of the API; the panel computes nothing,
 * the refund of fewer pieces too is the API's (the return quote of the order). A decision is based on the version shown;
 * a 409 (decided meanwhile, the request or the order changed) reads the card again and says why. One decision at a time;
 * an answer that comes after the view moved to another request is ignored.
 */
export function useReturnRequestDetail(requestId: MaybeRefOrGetter<string>) {
  const request = ref<ReturnRequest | null>(null);
  const loading = ref(false);
  const error = ref<string | null>(null);
  const forbidden = ref(false);
  const notFound = ref(false);
  const busy = ref(false);

  let latest = 0;

  async function load(): Promise<void> {
    const sent = ++latest;
    loading.value = true;
    try {
      const result = await getApiClient().GET("/api/v1/admin/return-requests/{requestId}", { params: { path: { requestId: toValue(requestId) } } });
      if (sent !== latest) {
        return;
      }
      if (result.data) {
        request.value = result.data;
        error.value = null;
        forbidden.value = false;
        notFound.value = false;
      } else if (result.response.status === 404) {
        request.value = null;
        error.value = null;
        forbidden.value = false;
        notFound.value = true;
      } else {
        error.value = loadFailureMessage(result.response.status);
        forbidden.value = result.response.status === 403;
        notFound.value = false;
      }
    } catch {
      if (sent === latest) {
        error.value = "Nie udało się pobrać zgłoszenia. Sprawdź połączenie z API.";
        forbidden.value = false;
        notFound.value = false;
      }
    } finally {
      if (sent === latest) {
        loading.value = false;
      }
    }
  }

  /** The card of the answer of a decision: newer than any read in flight, which is dropped. */
  function adopt(card: ReturnRequest): void {
    latest++;
    loading.value = false;
    request.value = card;
    error.value = null;
  }

  async function decide(
    send: (current: ReturnRequest) => Promise<WriteVerdict<ReturnRequest>>,
    what: string,
    unknown: string,
  ): Promise<DecisionResult> {
    const current = request.value;
    if (current === null || busy.value) {
      return { status: "failed", message: BUSY_MESSAGE };
    }
    busy.value = true;
    const sentFor = toValue(requestId);
    let result: DecisionResult;
    try {
      const verdict = await send(current);
      if (toValue(requestId) !== sentFor) {
        return { status: "ignored" };
      }
      if (verdict.kind === "success") {
        adopt(verdict.data);
        return { status: "saved" };
      }
      if (verdict.kind === "unknown") {
        return { status: "unknown", message: unknown };
      }
      switch (verdict.status) {
        case 422: {
          const { fields, message } = splitViolations(verdict.body, isDecisionField, "API odrzuciło decyzję (HTTP 422).");
          return { status: "invalid", fields: fieldMessages(fields), message };
        }
        case 409:
          result = { status: "conflict", message: problemDetail(verdict.body) ?? CONFLICT_MESSAGE };
          break;
        default:
          return { status: "failed", message: refusal(verdict.status, verdict.body, what) };
      }
    } finally {
      busy.value = false;
    }
    await load();
    return result;
  }

  /** Accepts the request at the version shown with the pieces given (all the requested ones when null) and the note (required by the API, like the note of every return). */
  function accept(lines: AcceptedPieces[] | null, note: string): Promise<DecisionResult> {
    return decide(
      (current) =>
        settleWrite(
          getApiClient().POST("/api/v1/admin/return-requests/{requestId}/acceptance", {
            params: { path: { requestId: current.id } },
            body: { version: current.version, note, lines },
          }),
        ),
      "przyjąć zgłoszenia",
      ACCEPT_UNKNOWN_MESSAGE,
    );
  }

  /** Rejects the request at the version shown with the reason for the customer. */
  function reject(reason: string): Promise<DecisionResult> {
    return decide(
      (current) =>
        settleWrite(
          getApiClient().POST("/api/v1/admin/return-requests/{requestId}/rejection", {
            params: { path: { requestId: current.id } },
            body: { version: current.version, reason },
          }),
        ),
      "odrzucić zgłoszenia",
      REJECT_UNKNOWN_MESSAGE,
    );
  }

  /** The refund of the pieces given, by the return quote of the order (it changes nothing). */
  async function quote(lines: AcceptedPieces[]): Promise<DecisionQuote> {
    const current = request.value;
    if (current === null) {
      return { status: "failed", message: NOT_FOUND_MESSAGE };
    }
    try {
      const result = await getApiClient().POST("/api/v1/admin/orders/{orderId}/return-quote", {
        params: { path: { orderId: current.orderId } },
        body: { lines },
      });
      if (result.data) {
        return { status: "quoted", amount: result.data.amount, currency: result.data.currency };
      }
      const status = result.response.status;
      if (status === 422) {
        const { fields, message } = splitViolations(result.error, isDecisionField, "API odrzuciło liczby sztuk (HTTP 422).");
        return { status: "invalid", fields: fieldMessages(fields), message };
      }
      return { status: "failed", message: refusal(status, result.error, "policzyć kwoty zwrotu") };
    } catch {
      return { status: "failed", message: "Nie udało się policzyć kwoty zwrotu. Sprawdź połączenie z API." };
    }
  }

  watch(
    () => toValue(requestId),
    () => {
      request.value = null;
      error.value = null;
      notFound.value = false;
      void load();
    },
  );

  onMounted(() => {
    void load();
  });

  onUnmounted(() => {
    latest++;
  });

  return { request, loading, error, forbidden, notFound, busy, retry: load, accept, reject, quote };
}
