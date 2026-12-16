<?php

declare(strict_types=1);

namespace App\Customer\UI\Http;

use App\Customer\Application\Query\AddressView;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A saved address of the customer.', required: ['id', 'fullName', 'phone', 'street', 'postalCode', 'city', 'country', 'isDefault'])]
final readonly class AddressResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(example: 'Jan Kowalski')]
        public string $fullName,
        #[OA\Property(description: '+48 and 9 digits.', example: '+48600100200')]
        public string $phone,
        #[OA\Property(example: 'ul. Długa 5/3')]
        public string $street,
        #[OA\Property(example: '00-950')]
        public string $postalCode,
        #[OA\Property(example: 'Warszawa')]
        public string $city,
        #[OA\Property(description: 'Always PL.', example: 'PL')]
        public string $country,
        public bool $isDefault,
    ) {
    }

    public static function of(AddressView $v): self
    {
        return new self($v->id, $v->fullName, $v->phone, $v->street, $v->postalCode, $v->city, 'PL', $v->isDefault);
    }
}
