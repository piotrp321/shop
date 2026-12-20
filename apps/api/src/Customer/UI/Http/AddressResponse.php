<?php

declare(strict_types=1);

namespace App\Customer\UI\Http;

use App\Customer\Application\Query\AddressView;

final readonly class AddressResponse
{
    public function __construct(
        public string $id,
        public string $fullName,
        public string $phone,
        public string $street,
        public string $postalCode,
        public string $city,
        public string $country,
        public bool $isDefault,
    ) {
    }

    public static function of(AddressView $v): self
    {
        return new self($v->id, $v->fullName, $v->phone, $v->street, $v->postalCode, $v->city, 'PL', $v->isDefault);
    }
}
