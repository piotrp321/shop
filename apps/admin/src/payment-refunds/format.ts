import type { components } from "@/api/schema";
import type { StatusVariant } from "@/orders/format";

type Provider = components["schemas"]["BackofficePaymentProvider"];
type PaymentStatus = components["schemas"]["OrderPayment"]["status"];
type RefundReason = components["schemas"]["PaymentRefund"]["reason"];

const providerLabels: Record<Provider, string> = {
  "demo-transfer": "Szybki przelew (demo)",
  "demo-card": "Karta płatnicza (demo)",
};

/** The name of a payment provider; one the panel does not know is shown as the API sent it. */
export function providerLabel(provider: Provider): string {
  return providerLabels[provider] ?? provider;
}

const statusLabels: Record<PaymentStatus, { label: string; variant: StatusVariant }> = {
  pending: { label: "W toku", variant: "warning" },
  succeeded: { label: "Zapłacona", variant: "success" },
  failed: { label: "Nieudana", variant: "danger" },
  cancelled: { label: "Anulowana", variant: "neutral" },
};

/** The label and the `Badge` variant of the status of a payment; an unknown status is shown as the API sent it. */
export function paymentStatusLabel(status: PaymentStatus): { label: string; variant: StatusVariant } {
  return statusLabels[status] ?? { label: status, variant: "neutral" };
}

const reasonLabels: Record<RefundReason, string> = {
  order_cancelled: "Zapłacono po anulowaniu",
  paid_after_deadline: "Zapłacono po terminie",
  duplicate: "Podwójna płatność",
};

/** Why a payment is to be refunded (docs/features/payment/spec.md, „Zwroty płatności w panelu”). */
export function refundReasonLabel(reason: RefundReason): string {
  return reasonLabels[reason] ?? reason;
}

/** The statuses of a payment that may still bring the money of a cancelled order: in progress or paid. */
export function mayBePaid(status: PaymentStatus): boolean {
  return status === "pending" || status === "succeeded";
}
