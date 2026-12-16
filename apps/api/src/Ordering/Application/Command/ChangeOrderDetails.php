<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

/**
 * A staff member corrects the contact, the shipping address or the pickup point and the billing details of an order
 * they saw at expectedVersion, before the shipment (docs/features/order-edit/spec.md). The address is null for an
 * order to a pickup point; pickupPointId null keeps the point of such an order.
 */
final readonly class ChangeOrderDetails
{
    /**
     * @param array{type: string, name: string, nip: ?string, street: string, postalCode: string, city: string}|null $billingDetails
     * @param string                                                                                                 $staffId        the `sub` of the backoffice token
     */
    public function __construct(
        public string $orderId,
        public int $expectedVersion,
        public string $email,
        public string $fullName,
        public string $phone,
        public ?string $street,
        public ?string $postalCode,
        public ?string $city,
        public ?string $pickupPointId,
        public ?array $billingDetails,
        public string $staffId,
        public string $staffUsername,
    ) {
    }
}
