<?php

declare(strict_types=1);

namespace App\Cart\Application\Port;

/**
 * The active delivery methods with their price and free delivery threshold; Pricing's quote computes their cost for
 * the cart (R12, R13).
 */
interface CartDelivery
{
    /**
     * @return list<CartDeliveryOption> by position, then by name
     */
    public function methods(): array;
}
