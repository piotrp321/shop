<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * The delivery of an order as Delivery prices it (QuoteDelivery, decision A2 of docs/features/delivery/spec.md): the
 * cost of a method for the goods of the order, so the placement charges what the cart showed for the same data.
 */
interface OrderDeliveryQuotes
{
    /**
     * @param string $methodId   a UUID in lower case
     * @param int    $goodsGross the gross of the goods after the discounts, in grosze
     *
     * @return QuotedDeliveryMethod|null null when the method is unknown or not active
     */
    public function quote(string $methodId, int $goodsGross): ?QuotedDeliveryMethod;

    /**
     * The current pickup point to copy into the order (docs/features/checkout-delivery/spec.md, D9).
     *
     * @param string $pointId a UUID in lower case
     *
     * @return array{code: string, name: string, street: string, postalCode: string, city: string, openingHours: string}|null null when unknown
     */
    public function pickupPoint(string $pointId): ?array;
}
