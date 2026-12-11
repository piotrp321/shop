<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The requests of an order for its detail in the panel, by their sequence (a list of ReturnRequestView).
 */
final readonly class ListOrderReturnRequests
{
    public function __construct(
        public string $orderId,
        public string $orderNumber,
    ) {
    }
}
