<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\View\SavedAddressView;

final readonly class BackofficeCustomerSavedAddressResponse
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

    public static function of(SavedAddressView $address): self
    {
        return new self($address->fullName, $address->phone, $address->street, $address->postalCode, $address->city, $address->isDefault);
    }
}
