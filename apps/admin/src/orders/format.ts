import type { components } from "@/api/schema";

export type OrderStatus = components["schemas"]["BackofficeOrderStatus"];
export type OrderTransition = components["schemas"]["BackofficeOrderTransition"];
export type PaymentState = components["schemas"]["BackofficeOrderPaymentState"];
type StatusChange = components["schemas"]["BackofficeOrderStatusChange"];
type CancellationReason = components["schemas"]["BackofficeOrder"]["cancellationReason"];

/** The variants of `Badge` that are the status colours of the panel. */
export type StatusVariant = "info" | "success" | "neutral" | "warning" | "danger";

/** The text colour of each status variant (whole class names, so that Tailwind finds them). */
export const STATUS_TEXT: Record<StatusVariant, string> = {
  success: "text-status-success",
  warning: "text-status-warning",
  danger: "text-status-danger",
  info: "text-status-info",
  neutral: "text-status-neutral",
};

const statusLabels: Record<OrderStatus, { label: string; variant: StatusVariant }> = {
  new: { label: "Czeka na płatność", variant: "warning" },
  paid: { label: "Do wysłania", variant: "info" },
  shipped: { label: "Wysłane", variant: "success" },
  delivered: { label: "Dostarczone", variant: "info" },
  cancelled: { label: "Anulowane", variant: "danger" },
  returned: { label: "Zwrócone", variant: "neutral" },
};

/** The label and the `Badge` variant of a status of an order; a status the panel does not know is shown as the API sent it. */
export function statusLabel(status: OrderStatus): { label: string; variant: StatusVariant } {
  return statusLabels[status] ?? { label: status, variant: "neutral" };
}

/** The statuses of the filter of the order list, in the order of the lifecycle. */
export const STATUS_OPTIONS: { label: string; value: OrderStatus }[] = (Object.keys(statusLabels) as OrderStatus[]).map((status) => ({
  label: statusLabels[status].label,
  value: status,
}));

const paymentLabels: Record<PaymentState, { label: string; variant: StatusVariant }> = {
  awaiting: { label: "Oczekuje na płatność", variant: "warning" },
  unpaid: { label: "Nieopłacone", variant: "warning" },
  paid: { label: "Opłacone", variant: "success" },
  refund_pending: { label: "Zwrot do wykonania", variant: "warning" },
  partially_refunded: { label: "Częściowo zwrócone", variant: "info" },
  refunded: { label: "Zwrócone", variant: "danger" },
};

/** The label and the status colour of the payment state the API derived; a state the panel does not know is shown as sent. */
export function paymentStateLabel(state: PaymentState): { label: string; variant: StatusVariant } {
  return paymentLabels[state] ?? { label: state, variant: "neutral" };
}

/** The payment states of the filter of the order list, in the order of the money's way. */
export const PAYMENT_OPTIONS: { label: string; value: PaymentState }[] = (Object.keys(paymentLabels) as PaymentState[]).map((state) => ({
  label: paymentLabels[state].label,
  value: state,
}));

/** Who made a change of the status: the staff member by user name, else the customer or the system. */
export function actorLabel(change: Pick<StatusChange, "actorType" | "staffUsername">): string {
  switch (change.actorType) {
    case "staff":
      return change.staffUsername ?? "Pracownik";
    case "customer":
      return "Klient";
    case "system":
      return "System";
    default:
      return String(change.actorType);
  }
}

const transitionLabels: Record<OrderTransition, string> = {
  ship: "Oznacz jako wysłane",
  deliver: "Oznacz jako dostarczone",
  cancel: "Anuluj zamówienie",
  return: "Przyjmij zwrot",
};

/** The label of the button (and the title of the dialog) of a change of the status. */
export function transitionLabel(transition: OrderTransition): string {
  return transitionLabels[transition] ?? transition;
}

/** The API requires a note to cancel and to register a return; the dialog asks for it before sending. */
export function noteRequired(transition: OrderTransition): boolean {
  return transition === "cancel" || transition === "return";
}

/** Why an order was cancelled, as the API names it; null for an order that was not cancelled. */
export function cancellationReasonLabel(reason: CancellationReason): string | null {
  switch (reason) {
    case "payment_timeout":
      return "Brak płatności w terminie";
    case "staff":
      return "Anulowane przez pracownika";
    default:
      return null;
  }
}
