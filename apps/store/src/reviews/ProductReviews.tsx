"use client";

import { BadgeCheckIcon } from "lucide-react";
import { useLayoutEffect, useRef, useState } from "react";
import { loadReviewsPage, type ProductReviews as Reviews, type PublishedReview } from "@/api/client";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { formatAverage, formatCount, formatReviewDay, ratingLabel } from "./format";
import { RatingStars } from "./RatingStars";
import { ReviewForm } from "./ReviewForm";

const MORE_FAILED = "Nie udało się wczytać kolejnych opinii. Spróbuj ponownie.";

/**
 * The tab „Opinie” of the product page, the reviews panel of the template: on the left the summary (the average, the
 * stars, „Na podstawie n opinii” and the bars of the ratings 5 to 1 with the shares the API computed) and the form of
 * the customer (`ReviewForm`, loaded in the browser); on the right the published reviews, the latest first, each with
 * the signature, „Potwierdzony zakup”, the day in Warsaw, the stars and the text. The summary and the first page come
 * with the HTML of the page (the same for everyone, kept by Varnish); „Pokaż więcej opinii” adds the next page from the
 * store's BFF and moves the focus to the first review it added.
 */
export function ProductReviews({ productId, reviews }: { productId: string; reviews: Reviews }) {
  const { summary } = reviews;
  const [items, setItems] = useState<PublishedReview[]>(reviews.items);
  const [nextPage, setNextPage] = useState(reviews.nextPage);
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState(false);
  // The id of the first review of the page just added; the effect after its render moves the focus there.
  const focusTarget = useRef<string | null>(null);

  useLayoutEffect(() => {
    if (focusTarget.current === null) return;
    document.getElementById(`review-${focusTarget.current}`)?.focus();
    focusTarget.current = null;
  });

  async function showMore() {
    if (busy || nextPage === null) return;
    setBusy(true);
    setFailed(false);
    const result = await loadReviewsPage(productId, nextPage);
    setBusy(false);
    if (result.status === "failed") {
      setFailed(true);
      return;
    }
    // A review published meanwhile moves the pages by one: a review already shown is not shown twice.
    const shown = new Set(items.map((item) => item.id));
    const added = result.data.items.filter((item) => !shown.has(item.id));
    focusTarget.current = added[0]?.id ?? null;
    setItems([...items, ...added]);
    setNextPage(result.data.nextPage);
  }

  return (
    <div className="grid gap-12 lg:grid-cols-12 lg:gap-16">
      <div className="flex flex-col gap-6 lg:col-span-4">
        <div data-testid="rating-summary" className="rounded-lg bg-background p-7">
          {summary.average === null ? (
            <p className="text-lg">Ten produkt nie ma jeszcze opinii.</p>
          ) : (
            <>
              <p className="flex items-baseline gap-2">
                <span className="text-[2.75rem] leading-none font-semibold tracking-[-0.03em]">{formatAverage(summary.average)}</span>
                <span className="text-soft-foreground">na 5</span>
              </p>
              <p className="sr-only">{ratingLabel(summary.average)}</p>
              <RatingStars rating={summary.average} className="mt-3 text-base" />
              <p className="mt-2 text-ui text-soft-foreground">
                Na podstawie <strong className="font-semibold text-foreground">{formatCount(summary.count)} opinii</strong>
              </p>
              <ul aria-label="Rozkład ocen" className="mt-6 flex flex-col gap-3 border-t border-border pt-6 text-ui">
                {summary.stars.map((star) => (
                  <li key={star.rating} className="flex items-center gap-3">
                    <span className="w-10 shrink-0 font-medium tabular-nums">
                      {star.rating} <span aria-hidden="true">★</span>
                      <span className="sr-only">{star.rating === 1 ? "gwiazdka" : star.rating === 5 ? "gwiazdek" : "gwiazdki"}:</span>
                    </span>
                    <span aria-hidden="true" className="h-1 flex-1 overflow-hidden rounded-full bg-muted">
                      <span className="block h-full rounded-full bg-sale" style={{ width: `${star.percent}%` }} />
                    </span>
                    <span className="w-10 text-right text-soft-foreground tabular-nums">{star.percent}%</span>
                  </li>
                ))}
              </ul>
            </>
          )}
        </div>
        <ReviewForm productId={productId} />
      </div>
      <div className="lg:col-span-8">
        {items.length === 0 ? (
          <p className="text-soft-foreground">Opinie kupujących pojawią się tutaj po publikacji.</p>
        ) : (
          <ol data-testid="review-list" className="divide-y divide-border">
            {items.map((review) => (
              <li key={review.id} id={`review-${review.id}`} tabIndex={-1} data-testid="review" className={`${review.body === null ? "py-5" : "py-8"} first:pt-0`}>
                {/* The stars stay on the right of the author at every width, however the signature and the badge wrap. */}
                <div className="flex items-start gap-x-4">
                  <div className="min-w-0 flex-1">
                    <p className="flex flex-wrap items-center gap-2 text-ui leading-[1.7] font-semibold">
                      {review.authorName}
                      {review.verifiedPurchase && (
                        <span className="inline-flex items-center gap-1 rounded-full bg-success-tint px-[0.45rem] py-[0.15rem] text-2xs font-semibold text-success">
                          <BadgeCheckIcon aria-hidden="true" className="size-3.5" />
                          Potwierdzony zakup
                        </span>
                      )}
                    </p>
                    <p className="text-ui leading-[1.7] text-soft-foreground">{formatReviewDay(review.publishedAt)}</p>
                  </div>
                  <span className="inline-flex shrink-0 pt-[0.4rem]">
                    <RatingStars rating={review.rating} className="text-xs" />
                    <span className="sr-only">{ratingLabel(review.rating)}</span>
                  </span>
                </div>
                {review.body !== null && <p className="mt-5 leading-[1.7] whitespace-pre-line text-soft-foreground wrap-anywhere">{review.body}</p>}
              </li>
            ))}
          </ol>
        )}
        <div aria-live="polite" className="contents">
          {failed && (
            <Alert variant="destructive" role="alert" className="mt-6">
              <AlertDescription>{MORE_FAILED}</AlertDescription>
            </Alert>
          )}
        </div>
        {nextPage !== null && (
          <Button type="button" variant="outline" className="mt-8" aria-disabled={busy || undefined} onClick={() => void showMore()}>
            {busy ? "Wczytywanie…" : "Pokaż więcej opinii"}
          </Button>
        )}
      </div>
    </div>
  );
}
