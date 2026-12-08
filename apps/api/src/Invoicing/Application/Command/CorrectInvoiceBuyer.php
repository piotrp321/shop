<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

/**
 * A staff member corrects the buyer of the invoice they saw at expectedVersion (D7), with the fields of the checkout.
 */
final readonly class CorrectInvoiceBuyer
{
    public function __construct(
        public string $invoiceId,
        public int $expectedVersion,
        public string $type,
        public string $name,
        public ?string $nip,
        public string $street,
        public string $postalCode,
        public string $city,
    ) {
    }
}
