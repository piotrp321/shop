<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * The delivery methods of an order as Delivery offers them (QuoteDelivery, docs/features/delivery/spec.md, A2): the
 * price and the threshold Pricing quotes the cost from, as for the cart, so the placement charges what the cart showed
 * for the same data.
 */
interface OrderDeliveryQuotes
{
    /**
     * The method with its price and free delivery threshold; Pricing's quote computes its cost for the order (R13).
     *
     * @param string $methodId a UUID in lower case
     *
     * @return QuotedDeliveryMethod|null null when the method is unknown or not active
     */
    public function method(string $methodId): ?QuotedDeliveryMethod;

    /**
     * The current pickup point to copy into the order (docs/features/checkout-delivery/spec.md, D9).
     *
     * @param string $pointId a UUID in lower case
     *
     * @return array{code: string, name: string, street: string, postalCode: string, city: string, openingHours: string}|null null when unknown
     */
    public function pickupPoint(string $pointId): ?array;
}
