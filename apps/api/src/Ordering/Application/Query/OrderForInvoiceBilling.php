<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The other billing details given at the placement: `company` with its NIP as 10 digits, or `person` without one.
 */
final readonly class OrderForInvoiceBilling
{
    public function __construct(
        public string $type,
        public string $name,
        public ?string $nip,
        public string $street,
        public string $postalCode,
        public string $city,
        public string $country,
    ) {
    }
}
