<?php

declare(strict_types=1);

namespace App\Review\Application\View;

use App\Review\Application\Port\ListedReview;

/**
 * A review in the list of the panel, with the current name of its product (null when Catalog no longer knows it).
 */
final readonly class BackofficeReviewView
{
    public function __construct(public ListedReview $review, public ?string $productName)
    {
    }
}
