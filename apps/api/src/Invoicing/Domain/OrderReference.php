<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * The order of a document: its id and number, when it was placed (the retention counts from it), its customer (null
 * for a guest), whether it is demo data and its total gross in grosze, which the invoice must equal.
 */
final readonly class OrderReference
{
    public function __construct(
        public string $orderId,
        public string $orderNumber,
        public \DateTimeImmutable $placedAt,
        public ?string $customerId,
        public bool $demo,
        public int $totalGross,
    ) {
    }
}
