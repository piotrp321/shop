import type { components } from "@/api/schema";
import type { StatusVariant } from "@/orders/format";

export type InvoiceKind = components["schemas"]["BackofficeInvoiceKind"];
export type CorrectionKind = components["schemas"]["BackofficeInvoiceCorrectionKind"];
export type KsefStatus = components["schemas"]["BackofficeKsefStatus"];

const kindLabels: Record<InvoiceKind, string> = {
  invoice: "Faktura VAT",
  correction: "Korekta",
};

const correctionLabels: Record<NonNullable<CorrectionKind>, string> = {
  return: "Korekta – zwrot",
  buyer: "Korekta danych nabywcy",
  zero: "Korekta do zera",
};

/** The name of the kind of a document: „Faktura VAT”, or the correction by what it corrects. */
export function documentKindLabel(kind: InvoiceKind, correctionKind: CorrectionKind): string {
  if (kind === "correction" && correctionKind !== null) {
    return correctionLabels[correctionKind] ?? kindLabels.correction;
  }
  return kindLabels[kind] ?? kind;
}

/** The kinds of the filter of the invoice list. */
export const KIND_OPTIONS: { label: string; value: InvoiceKind }[] = [
  { value: "invoice", label: "Faktury VAT" },
  { value: "correction", label: "Korekty" },
];

const ksefLabels: Record<KsefStatus, { label: string; variant: StatusVariant }> = {
  off: { label: "Poza KSeF", variant: "neutral" },
  queued: { label: "W kolejce", variant: "info" },
  waiting: { label: "Czeka na KSeF", variant: "warning" },
  pending: { label: "Wysłany", variant: "info" },
  accepted: { label: "Przyjęty", variant: "success" },
  rejected: { label: "Odrzucony", variant: "danger" },
};

/** The label and the `Badge` variant of a state in KSeF; a state the panel does not know is shown as the API sent it. */
export function ksefStatusLabel(status: KsefStatus): { label: string; variant: StatusVariant } {
  return ksefLabels[status] ?? { label: status, variant: "neutral" };
}

/** The states of the filter of the invoice list, in the order of the flow. */
export const KSEF_STATUS_OPTIONS: { label: string; value: KsefStatus }[] = (Object.keys(ksefLabels) as KsefStatus[]).map((status) => ({
  label: ksefLabels[status].label,
  value: status,
}));
