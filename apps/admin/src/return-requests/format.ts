import type { components } from "@/api/schema";
import type { StatusVariant } from "@/orders/format";

export type ReturnRequestKind = components["schemas"]["BackofficeReturnRequestKind"];
export type ReturnRequestReason = components["schemas"]["BackofficeReturnRequestReason"];
export type ReturnRequestStatus = components["schemas"]["BackofficeReturnRequestStatus"];

const kindLabels: Record<ReturnRequestKind, string> = {
  withdrawal: "Zwrot",
  complaint: "Reklamacja",
};

// The reasons as the customer chose them in the shop (docs/features/post-sale/spec.md, „Zgłoszenie”).
const reasonLabels: Record<ReturnRequestReason, string> = {
  changed_mind: "Rezygnuję z zakupu",
  wrong_size: "Nie pasuje rozmiar",
  not_as_expected: "Produkt nie spełnia oczekiwań",
  damaged: "Produkt uszkodzony",
  defective: "Produkt wadliwy",
  not_as_described: "Niezgodny z opisem",
  wrong_item: "Otrzymano inny produkt",
  other: "Inny powód",
};

const statusLabels: Record<ReturnRequestStatus, { label: string; variant: StatusVariant }> = {
  submitted: { label: "Zgłoszone", variant: "warning" },
  accepted: { label: "Przyjęte", variant: "success" },
  rejected: { label: "Odrzucone", variant: "neutral" },
};

/** „Zwrot” or „Reklamacja”; a kind the panel does not know is shown as the API sent it. */
export function kindLabel(kind: ReturnRequestKind): string {
  return kindLabels[kind] ?? kind;
}

/** The reason the customer chose, or a dash when they gave none (an ordinary return needs none). */
export function reasonLabel(reason: ReturnRequestReason | null): string {
  return reason === null ? "—" : (reasonLabels[reason] ?? reason);
}

/** The label and the `Badge` variant of the status of a request. */
export function requestStatusLabel(status: ReturnRequestStatus): { label: string; variant: StatusVariant } {
  return statusLabels[status] ?? { label: status, variant: "neutral" };
}

export const KIND_OPTIONS: { label: string; value: ReturnRequestKind }[] = (Object.keys(kindLabels) as ReturnRequestKind[]).map((kind) => ({ label: kindLabels[kind], value: kind }));

export const STATUS_OPTIONS: { label: string; value: ReturnRequestStatus }[] = (Object.keys(statusLabels) as ReturnRequestStatus[]).map((status) => ({
  label: statusLabels[status].label,
  value: status,
}));
