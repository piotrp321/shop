<?php

declare(strict_types=1);

namespace App\Review\Application\View;

use App\Review\Application\Port\ListedReview;
use App\Review\Domain\ProductReview;

/**
 * The review of the customer as they see it, with its status (D4).
 */
final readonly class OwnReviewView
{
    public function __construct(
        public int $rating,
        public ?string $body,
        public string $status,
        public \DateTimeImmutable $submittedAt,
    ) {
    }

    public static function of(ProductReview $review): self
    {
        return new self($review->rating(), $review->body(), $review->status()->value, $review->submittedAt());
    }

    public static function listed(ListedReview $review): self
    {
        return new self($review->rating, $review->body, $review->status, $review->submittedAt);
    }
}
