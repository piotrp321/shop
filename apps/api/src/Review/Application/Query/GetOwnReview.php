<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

/**
 * Whether the customer may review the product and their review of it.
 */
final readonly class GetOwnReview
{
    public function __construct(public string $productId, public string $customerId)
    {
    }
}
