<?php

declare(strict_types=1);

namespace App\Review\Application\Command;

/**
 * A customer writes their review of a product: the first one or a change of it.
 */
final readonly class WriteReview
{
    public function __construct(
        public string $productId,
        public string $customerId,
        public string $customerName,
        public int $rating,
        public ?string $body,
    ) {
    }
}
