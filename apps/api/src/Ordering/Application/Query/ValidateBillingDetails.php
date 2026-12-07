<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * Billing details given outside an order (Invoicing: the correction of the buyer, the remembered details), checked by
 * the rules of the checkout. The answer is a BillingDetailsView; a refusal throws InvalidBillingDetails with the field.
 */
final readonly class ValidateBillingDetails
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
