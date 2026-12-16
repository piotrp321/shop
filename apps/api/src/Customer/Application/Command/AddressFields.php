<?php

declare(strict_types=1);

namespace App\Customer\Application\Command;

use App\Customer\Domain\Address;
use App\Customer\Domain\InvalidAddress;

/**
 * The fields of an address as they came, checked by Address::of.
 */
final readonly class AddressFields
{
    public function __construct(
        public string $fullName,
        public string $phone,
        public string $street,
        public string $postalCode,
        public string $city,
    ) {
    }

    /**
     * @throws InvalidAddress
     */
    public function address(): Address
    {
        return Address::of($this->fullName, $this->phone, $this->street, $this->postalCode, $this->city);
    }
}
