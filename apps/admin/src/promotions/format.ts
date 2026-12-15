import { formatMoney } from "@/prices/format";
import type { PromotionListItem, PromotionStatus } from "./usePromotionList";

/** Promotions are priced in złoty only; the API sends the amounts in grosze without a currency. */
export const CURRENCY = "PLN";

/** The variants of `Badge` that are the status colours of the panel. */
type BadgeVariant = "info" | "success" | "neutral";

const statuses: Record<PromotionStatus, { label: string; variant: BadgeVariant }> = {
  planned: { label: "Zaplanowana", variant: "info" },
  active: { label: "Aktywna", variant: "success" },
  ended: { label: "Zakończona", variant: "neutral" },
};

/** The label and the `Badge` variant of a status the API reports. */
export function statusLabel(status: PromotionStatus): string {
  return statuses[status].label;
}

export function statusVariant(status: PromotionStatus): BadgeVariant {
  return statuses[status].variant;
}

export const STATUS_FILTER_OPTIONS: { label: string; value: "all" | PromotionStatus }[] = [
  { label: "Wszystkie", value: "all" },
  { label: "Zaplanowane", value: "planned" },
  { label: "Aktywne", value: "active" },
  { label: "Zakończone", value: "ended" },
];

export const TYPE_FILTER_OPTIONS: { label: string; value: "all" | PromotionListItem["type"] }[] = [
  { label: "Wszystkie", value: "all" },
  { label: "Katalogowe", value: "catalog" },
  { label: "Koszykowe", value: "cart" },
];

const TYPE_LABELS: Record<PromotionListItem["type"], string> = { catalog: "Katalogowa", cart: "Koszykowa" };

/** „Katalogowa” or „Koszykowa”. */
export function typeLabel(type: PromotionListItem["type"]): string {
  return TYPE_LABELS[type];
}

/** The benefit as the API describes it: a percent, an amount in grosze, or the free delivery. */
export function formatBenefit(kind: PromotionListItem["benefitKind"], value: number | null | undefined): string {
  if (kind === "free_delivery" || value === null || value === undefined) {
    return "Darmowa dostawa";
  }
  return kind === "percent" ? `${value}%` : formatMoney(value, CURRENCY);
}

/** What a promotion covers: its variants, its category, or the minimum value of an order. */
export function formatScope(promotion: Pick<PromotionListItem, "type" | "variantCount" | "categoryId" | "categoryName" | "minimumOrderGross">): string {
  if (promotion.type === "cart") {
    return promotion.minimumOrderGross === null || promotion.minimumOrderGross === undefined ? "—" : `od ${formatMoney(promotion.minimumOrderGross, CURRENCY)}`;
  }
  if (promotion.categoryId) {
    return promotion.categoryName ? `Kategoria: ${promotion.categoryName}` : "Kategoria (usunięta)";
  }
  return `Warianty: ${promotion.variantCount}`;
}
