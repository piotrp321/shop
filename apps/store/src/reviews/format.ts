// The texts of the ratings and the reviews. The API gives the average (one decimal), the counts and the shares; the
// store only writes them in Polish.

const ONE_DECIMAL = new Intl.NumberFormat("pl-PL", { minimumFractionDigits: 1, maximumFractionDigits: 1 });
const WHOLE = new Intl.NumberFormat("pl-PL");
const WARSAW_DAY = new Intl.DateTimeFormat("pl-PL", { timeZone: "Europe/Warsaw", day: "numeric", month: "long", year: "numeric" });

/** The average with a decimal comma: 4.7 is „4,7”, 5 is „5,0”. */
export const formatAverage = (average: number) => ONE_DECIMAL.format(average);

/** A count with the Polish grouping: 1842 is „1842”, 12345 is „12 345”. */
export const formatCount = (count: number) => WHOLE.format(count);

/** What a screen reader hears for the stars: „Ocena 4,7 na 5”. */
export const ratingLabel = (rating: number) => `Ocena ${formatAverage(rating)} na 5`;

/** The day of a moment from the API in Warsaw, e.g. „12 października 2026”; the same on the server and in any browser. */
export function formatReviewDay(iso: string): string {
  const moment = new Date(iso);
  return Number.isNaN(moment.getTime()) ? "" : WARSAW_DAY.format(moment);
}

/** The statuses of the own review as the customer sees them. */
export const OWN_REVIEW_STATUS = {
  pending: "Oczekuje na moderację",
  approved: "Opublikowana",
  rejected: "Odrzucona",
} as const;

/** The longest text of a review the API takes (after trimming), shown by the counter of the form. */
export const REVIEW_BODY_LIMIT = 2000;
