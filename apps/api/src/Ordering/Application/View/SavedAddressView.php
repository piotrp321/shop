<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

/**
 * An address of the address book of a customer account, as the card of the customer in the panel shows it.
 */
final readonly class SavedAddressView
{
    public function __construct(
        public string $fullName,
        public string $phone,
        public string $street,
        public string $postalCode,
        public string $city,
        public bool $isDefault,
    ) {
    }
}
