<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

use App\Ordering\Domain\BillingDetails;

/**
 * Other details for the invoice given at the placement: `company` with its NIP or `person` without one.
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
        public string $country,
    ) {
    }

    public static function of(?BillingDetails $billing): ?self
    {
        return null === $billing ? null : new self($billing->type(), $billing->name(), $billing->nip(), $billing->street(), $billing->postalCode(), $billing->city(), $billing->country());
    }
}
