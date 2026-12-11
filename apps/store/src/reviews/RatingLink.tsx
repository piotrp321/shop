"use client";

import { openProductTab } from "@/catalog/ProductTabs";
import { formatAverage, formatCount, ratingLabel } from "./format";
import { RatingStars } from "./RatingStars";

/** The id of the panel of the reviews on the product page, the address that leads to it. */
export const REVIEWS_ANCHOR = "opinie";

/**
 * The rating under the name of the product, as the template: the stars, the average and the count, a link that opens the
 * tab „Opinie” and scrolls to it (without JavaScript the address `#opinie` leads to the panel).
 */
export function RatingLink({ average, count }: { average: number; count: number }) {
  return (
    <a
      href={`#${REVIEWS_ANCHOR}`}
      data-testid="product-rating"
      aria-label={`${ratingLabel(average)}. Opinie: ${formatCount(count)}`}
      onClick={(event) => {
        event.preventDefault();
        openProductTab("reviews");
      }}
      className="inline-flex items-center gap-1.5 self-start text-ui leading-none text-foreground hover:text-primary"
    >
      <RatingStars rating={average} />
      {formatAverage(average)} ({formatCount(count)})
    </a>
  );
}
