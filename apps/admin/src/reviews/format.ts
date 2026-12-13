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
  rejected: { label: "Odrzucona", variant: "danger" },
};

/** The label and the colour of a status; a status the panel does not know is shown as the API sent it. */
export function reviewStatusLabel(status: ReviewStatus): { label: string; variant: StatusVariant } {
  return statusLabels[status] ?? { label: status, variant: "neutral" };
}

/** „4 z 5 gwiazdek” for the screen readers; the stars themselves are decorative. */
export function ratingText(rating: number): string {
  return `Ocena: ${rating} z 5`;
}

/** „5 gwiazdek”, „4 gwiazdki”, „1 gwiazdka”: the label of a row of the distribution of ratings. */
export function starsLabel(rating: number): string {
  if (rating === 1) {
    return "1 gwiazdka";
  }
  return rating >= 2 && rating <= 4 ? `${rating} gwiazdki` : `${rating} gwiazdek`;
}

const averageFormatter = new Intl.NumberFormat("pl-PL", { minimumFractionDigits: 1, maximumFractionDigits: 1 });

/** The average of the API (one decimal) with a Polish decimal comma: „4,2”. */
export function formatAverage(average: number): string {
  return averageFormatter.format(average);
}

const countFormatter = new Intl.NumberFormat("pl-PL");

/** „Na podstawie 1 opublikowanej opinii”, „… 245 opublikowanych opinii”. */
export function basedOnText(count: number): string {
  return count === 1 ? "Na podstawie 1 opublikowanej opinii" : `Na podstawie ${countFormatter.format(count)} opublikowanych opinii`;
}

/** The initials of the signature of a review („Jan K.” → „JK”) for its avatar. */
export function signatureInitials(authorName: string): string {
  const letters = authorName
    .split(/\s+/u)
    .map((part) => [...part.replace(/[^\p{L}\p{N}]/gu, "")][0])
    .filter((letter) => letter !== undefined)
    .slice(0, 2);
  return letters.length === 0 ? "?" : letters.join("").toLocaleUpperCase("pl");
}

// Poland is the only market: the moment of a review in Polish time, the date and the time apart as the pattern shows them.
const dateFormatter = new Intl.DateTimeFormat("pl-PL", { timeZone: "Europe/Warsaw", day: "2-digit", month: "2-digit", year: "numeric" });
const timeFormatter = new Intl.DateTimeFormat("pl-PL", { timeZone: "Europe/Warsaw", hour: "2-digit", minute: "2-digit", hourCycle: "h23" });

/** The date („12.11.2026”) and the time („11:00”) of a moment of the API; a value that is no moment is the date as it came. */
export function dateAndTime(moment: string): { date: string; time: string } {
  const value = new Date(moment);
  return Number.isNaN(value.getTime()) ? { date: moment, time: "" } : { date: dateFormatter.format(value), time: timeFormatter.format(value) };
}
