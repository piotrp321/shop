<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * Billing details normalised by the rules of the checkout: `company` with a NIP of 10 digits, or `person` without one.
 */
final readonly class BillingDetailsView
{
    public function __construct(
        public string $type,
        public string $name,
        public ?string $nip,
        public string $street,
        public string $postalCode,
        public string $city,
    ) {
    }
}
