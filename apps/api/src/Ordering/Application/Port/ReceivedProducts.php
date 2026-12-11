<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * Whether a customer received a product: an order of theirs with the product (any variant) that was delivered, also
 * one returned later. Read-only, without locks.
 */
interface ReceivedProducts
{
    /**
     * @param string $customerId the `sub` of the token of the customer
     * @param string $productId  a UUID in lower case
     */
    public function received(string $customerId, string $productId): bool;
}
