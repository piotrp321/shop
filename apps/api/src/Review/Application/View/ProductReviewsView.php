<?php

declare(strict_types=1);

namespace App\Review\Application\View;

use App\Review\Application\Port\PublishedReview;

/**
 * A page of the published reviews of a product with the summary of its ratings.
 */
final readonly class ProductReviewsView
{
    /**
     * @param list<PublishedReview> $items
     */
    public function __construct(public RatingSummaryView $summary, public array $items, public ?int $nextPage)
    {
    }
}
