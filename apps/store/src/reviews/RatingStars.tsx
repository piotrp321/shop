import type { CSSProperties } from "react";
import { cn } from "@/lib/utils";

/**
 * The five stars of a rating (`rating-stars`, the template's `.product-rating`), filled to the rating; 1 em high, so the
 * text size of the class sets the size. Decorative: the rating is said in text next to them (`ratingLabel`).
 */
export function RatingStars({ rating, className }: { rating: number; className?: string }) {
  return <span aria-hidden="true" data-rating={rating} className={cn("rating-stars", className)} style={{ "--rating": rating } as CSSProperties} />;
}
