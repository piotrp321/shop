<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

use App\Review\Application\Port\ReviewReader;
use App\Review\Application\View\ProductReviewsView;
use App\Review\Application\View\RatingSummaryView;
use App\Review\Domain\ProductRating;
use App\Review\Domain\ProductRatings;
use App\Review\Domain\ReviewNotFound;
use App\Review\Domain\ReviewUuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A product without published reviews, also one Catalog does not know, has an empty summary and no items.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetProductReviewsHandler
{
    public function __construct(private ProductRatings $ratings, private ReviewReader $reader)
    {
    }

    /**
     * @throws ReviewNotFound the product id is no UUID
     */
    public function __invoke(GetProductReviews $query): ProductReviewsView
    {
        if (!ReviewUuid::isValid($query->productId)) {
            throw ReviewNotFound::product();
        }
        if ($query->page < 1 || $query->page > GetProductReviews::MAX_PAGE) {
            throw new \InvalidArgumentException('The page is out of range.');
        }
        $productId = strtolower($query->productId);
        $rating = $this->ratings->of([$productId])[$productId] ?? ProductRating::none();
        $items = 0 === $rating->count() ? [] : $this->reader->published($productId, ($query->page - 1) * GetProductReviews::PER_PAGE, GetProductReviews::PER_PAGE + 1);
        $hasNext = \count($items) > GetProductReviews::PER_PAGE && $query->page < GetProductReviews::MAX_PAGE;

        return new ProductReviewsView(
            RatingSummaryView::of($rating),
            \array_slice($items, 0, GetProductReviews::PER_PAGE),
            $hasNext ? $query->page + 1 : null,
        );
    }
}
