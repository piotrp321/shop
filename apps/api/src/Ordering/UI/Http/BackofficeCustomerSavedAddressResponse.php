<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\View\SavedAddressView;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'An address of the address book of the customer account: its current data, unlike the copies in its orders.', required: ['fullName', 'phone', 'street', 'postalCode', 'city', 'isDefault'])]
final readonly class BackofficeCustomerSavedAddressResponse
{
    public function __construct(
        #[OA\Property(example: 'Anna Nowak')]
        public string $fullName,
        #[OA\Property(example: '+48600100200')]
        public string $phone,
        #[OA\Property(example: 'Długa 1')]
        public string $street,
        #[OA\Property(example: '00-950')]
        public string $postalCode,
        #[OA\Property(example: 'Warszawa')]
        public string $city,
        #[OA\Property(description: 'The address the checkout fills in first; exactly one address of a book is the default.', example: true)]
        public bool $isDefault,
    ) {
    }

    public static function of(SavedAddressView $address): self
    {
        return new self($address->fullName, $address->phone, $address->street, $address->postalCode, $address->city, $address->isDefault);
    }
}
