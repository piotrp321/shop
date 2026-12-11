import type { components } from "@/api/schema";
import type { StatusVariant } from "@/orders/format";

export type ReviewStatus = components["schemas"]["BackofficeReviewStatus"];
/** The filter of the list: one status or all of them. */
export type ReviewStatusFilter = ReviewStatus | "all";

/** The options of the filter „Status”, the reviews to moderate first (docs/features/reviews/spec.md, „Panel”). */
export const STATUS_OPTIONS: { value: ReviewStatusFilter; label: string }[] = [
  { value: "pending", label: "Do moderacji" },
  { value: "approved", label: "Opublikowane" },
  { value: "rejected", label: "Odrzucone" },
  { value: "all", label: "Wszystkie" },
];

const statusLabels: Record<ReviewStatus, { label: string; variant: StatusVariant }> = {
  pending: { label: "Do moderacji", variant: "warning" },
  approved: { label: "Opublikowana", variant: "success" },
  rejected: { label: "Odrzucona", variant: "neutral" },
};

/** The label and the colour of a status; a status the panel does not know is shown as the API sent it. */
export function reviewStatusLabel(status: ReviewStatus): { label: string; variant: StatusVariant } {
  return statusLabels[status] ?? { label: status, variant: "neutral" };
}

/** „4 z 5 gwiazdek” for the screen readers; the stars themselves are decorative. */
export function ratingText(rating: number): string {
  return `Ocena: ${rating} z 5`;
}
