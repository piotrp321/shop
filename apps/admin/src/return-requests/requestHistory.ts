import type { components } from "@/api/schema";

type ReturnRequest = components["schemas"]["BackofficeReturnRequest"];
type OrderReturn = components["schemas"]["BackofficeOrderReturn"];
type OrderInvoice = components["schemas"]["BackofficeInvoiceDocument"];

export interface HistoryEntry {
  key: "submitted" | "decided" | "refunded" | "restocked" | "corrected";
  at: string;
  title: string;
  /** Who did it: „Klient” for the submission, the username of staff for the rest. */
  actor: string | null;
  note: string | null;
  /** The card of the correction. */
  invoiceId?: string;
}

/**
 * The history of a request (docs/features/post-sale/spec.md, „Panel”), from what the API already gives and nothing kept
 * apart: the submission and the decision of the request; once accepted, the refund made, the restock and the correction
 * of the invoice of its return (`return`, the return of the order with the request's `returnId`, and `correction`, the
 * document of the order with that return's ordinal). Oldest first.
 */
export function requestHistory(request: ReturnRequest, orderReturn: OrderReturn | null, correction: OrderInvoice | null): HistoryEntry[] {
  const entries: HistoryEntry[] = [{ key: "submitted", at: request.submittedAt, title: "Zgłoszenie złożone", actor: "Klient", note: request.description }];
  if (request.decidedAt !== null) {
    entries.push({
      key: "decided",
      at: request.decidedAt,
      title: request.status === "accepted" ? `Przyjęte, zarejestrowano zwrot${orderReturn ? ` ${orderReturn.sequence}` : ""}` : "Odrzucone",
      actor: request.decidedBy?.username ?? null,
      note: request.status === "accepted" ? (orderReturn?.note ?? null) : request.rejectionReason,
    });
  }
  if (orderReturn?.refund.completedAt) {
    entries.push({ key: "refunded", at: orderReturn.refund.completedAt, title: "Zwrot pieniędzy wykonany", actor: orderReturn.refund.completedByUsername, note: orderReturn.refund.note });
  }
  if (orderReturn?.restock) {
    entries.push({ key: "restocked", at: orderReturn.restock.restockedAt, title: "Towar przyjęty na stan", actor: orderReturn.restock.staffUsername, note: orderReturn.restock.note });
  }
  if (correction !== null) {
    entries.push({ key: "corrected", at: correction.issuedAt, title: `Wystawiono korektę ${correction.number}`, actor: null, note: null, invoiceId: correction.invoiceId });
  }
  // The sort is stable: entries of the same moment keep the order above.
  return entries.sort((a, b) => Date.parse(a.at) - Date.parse(b.at));
}
