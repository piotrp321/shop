<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\OrderAccess;

/**
 * An order as its buyer sees it in the store: the customer in the history of the account (by the `sub` of the token),
 * a guest on the page of the order status (by the access token of the order).
 */
final readonly class GetCustomerOrder
{
    /**
     * @param string $orderId a UUID; anything else is an unknown order
     */
    public function __construct(
        public string $orderId,
        public OrderAccess $access,
    ) {
    }
}
