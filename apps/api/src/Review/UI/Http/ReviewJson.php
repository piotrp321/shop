<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Application\Port\PublishedReview;
use App\Review\Application\View\BackofficeReviewListView;
use App\Review\Application\View\BackofficeReviewView;
use App\Review\Application\View\OwnReviewStateView;
use App\Review\Application\View\OwnReviewView;
use App\Review\Application\View\ProductReviewsView;
use App\Review\Application\View\RatingSummaryView;
use App\Shared\UI\Http\BoundedCountResponse;

/**
 * The bodies of the review endpoints, in the schemas of openapi.json and openapi-admin.json: ProductReviews, OwnReviewState and
 * OwnReview (store), BackofficeReviewList, BackofficeReview and RatingSummary (panel). Moments in RFC 3339 and UTC.
 */
final class ReviewJson
{
    /**
     * @return array<string, mixed>
     */
    public static function productReviews(ProductReviewsView $view): array
    {
        return [
            'summary' => self::summary($view->summary),
            'items' => array_map(static fn (PublishedReview $review): array => [
                'id' => $review->id,
                'authorName' => $review->authorName,
                'rating' => $review->rating,
                'body' => $review->body,
                'publishedAt' => self::utc($review->publishedAt),
                'verifiedPurchase' => true,
            ], $view->items),
            'nextPage' => $view->nextPage,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function summary(RatingSummaryView $summary): array
    {
        return ['average' => $summary->average, 'count' => $summary->count, 'stars' => $summary->stars];
    }

    /**
     * @return array<string, mixed>
     */
    public static function ownState(OwnReviewStateView $view): array
    {
        return ['eligible' => $view->eligible, 'review' => null === $view->review ? null : self::own($view->review)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function own(OwnReviewView $review): array
    {
        return [
            'rating' => $review->rating,
            'body' => $review->body,
            'status' => $review->status,
            'submittedAt' => self::utc($review->submittedAt),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function backofficeList(BackofficeReviewListView $list): array
    {
        return [
            'items' => array_map(self::backoffice(...), $list->items),
            'nextCursor' => $list->nextCursor,
            'total' => BoundedCountResponse::ofNullable($list->total),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function backoffice(BackofficeReviewView $view): array
    {
        $review = $view->review;

        return [
            'id' => $review->id,
            'version' => $review->version,
            'productId' => $review->productId,
            'productName' => $view->product?->name,
            'productImage' => $view->product?->thumbnail,
            'authorName' => $review->authorName,
            'rating' => $review->rating,
            'body' => $review->body,
            'status' => $review->status,
            'submittedAt' => self::utc($review->submittedAt),
        ];
    }

    private static function utc(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}
