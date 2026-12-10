<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

/**
 * A line of a request in the panel: the variant as ordered, its pieces ordered, returned so far and requested.
 */
final readonly class BackofficeReturnRequestLineView
{
    public function __construct(
        public string $variantId,
        public string $productName,
        public string $variantLabel,
        public int $orderedQuantity,
        public int $returnedQuantity,
        public int $requestedQuantity,
    ) {
    }
}
