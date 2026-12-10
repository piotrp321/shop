<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * An order as Invoicing copies it: amounts in grosze, rates in basis points, moments as stored. The status is the one
 * of the panel (`new`, `paid`, `shipped`, `delivered`, `cancelled`, `returned`). After the retention
 * (personalDataRemoved) the contact, the address and the billing details are gone: email is null, the names and the
 * address are empty and billing is null. The returns oldest first, each with its own refund; returnedAt is the moment
 * the last piece came back (null while something has not).
 */
final readonly class OrderForInvoice
{
    /**
     * @param list<OrderForInvoiceLine>          $lines          in the order of the order
     * @param list<OrderForInvoiceDeliveryShare> $deliveryShares the delivery by rate, empty for a free delivery or none
     * @param list<OrderForInvoiceReturn>        $returns        oldest first, empty without a return
     */
    public function __construct(
        public string $orderId,
        public string $number,
        public string $status,
        public bool $demo,
        public ?string $customerId,
        public \DateTimeImmutable $placedAt,
        public ?\DateTimeImmutable $paidAt,
        public ?\DateTimeImmutable $shippedAt,
        public ?\DateTimeImmutable $returnedAt,
        public bool $personalDataRemoved,
        public ?string $email,
        public string $fullName,
        public string $street,
        public string $postalCode,
        public string $city,
        public string $country,
        public ?OrderForInvoiceBilling $billing,
        public array $lines,
        public ?string $deliveryMethodName,
        public array $deliveryShares,
        public int $totalGross,
        public string $currency,
        public array $returns,
    ) {
    }
}
