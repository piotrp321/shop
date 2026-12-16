<?php

declare(strict_types=1);

namespace App\Review\Application\Port;

/**
 * Who may review a product (D3): a customer with an order in which the product (any variant) was delivered. A return
 * does not take the right away. The adapter asks Ordering.
 */
interface PurchasedProducts
{
    public function received(string $customerId, string $productId): bool;
}
