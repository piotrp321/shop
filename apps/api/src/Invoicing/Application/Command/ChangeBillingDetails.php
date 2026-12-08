<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

/**
 * Set the remembered billing details of a customer from the account (docs/features/invoicing/spec.md, F4).
 */
final readonly class ChangeBillingDetails
{
    public function __construct(
        public string $customerId,
        public string $type,
        public string $name,
        public ?string $nip,
        public string $street,
        public string $postalCode,
        public string $city,
    ) {
    }
}
