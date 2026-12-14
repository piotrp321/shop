<?php

declare(strict_types=1);

namespace App\DemoData\Orders;

/**
 * The delivery of a generated order, copied as PlaceOrder copies it: the method (id, name, tracking template), its cost
 * split over the VAT rates of the goods (rows of ordering_order_delivery_vat; none for a free delivery), the pickup point
 * of an order to a pickup point (jsonb `pickup_point`; such an order has no shipping address but the billing details,
 * which carry the address of the contact), the billing details of a company buyer of any method (CompanyBuyers) and the tracking number of a shipped order of a method with a template.
 */
final readonly class DeliverySpec
{
    /**
     * @param list<array{rateBp: int, gross: int, net: int, vat: int}>                                                       $shares
     * @param array{code: string, name: string, street: string, postalCode: string, city: string, openingHours: string}|null $pickupPoint
     * @param array{type: string, name: string, nip: ?string, street: string, postalCode: string, city: string}|null          $billing
     */
    public function __construct(
        public string $methodId,
        public string $methodName,
        public ?string $trackingUrlTemplate,
        public int $gross,
        public int $net,
        public int $vat,
        public array $shares,
        public ?array $pickupPoint,
        public ?array $billing,
        public ?string $trackingNumber,
    ) {
    }
}
