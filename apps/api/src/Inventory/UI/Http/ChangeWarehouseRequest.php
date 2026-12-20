<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Domain\Warehouse\Warehouse;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/warehouses/{id}. Strict types; every key is required (RequiredKeysBody). The code is
 * no key of it, so like any unknown key of a body of the panel one sent is ignored (M4).
 */
final readonly class ChangeWarehouseRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: WarehouseBodyRules::NAME),
            new Assert\Type('string', message: WarehouseBodyRules::NAME),
            new Assert\Callback(WarehouseBodyRules::NAME_VALUE),
        ])]
        public mixed $name,
        #[Assert\Sequentially([
            new Assert\NotNull(message: WarehouseBodyRules::PRIORITY),
            new Assert\Type('integer', message: WarehouseBodyRules::PRIORITY),
            new Assert\Range(notInRangeMessage: WarehouseBodyRules::PRIORITY, min: 1, max: Warehouse::MAX_PRIORITY),
        ])]
        public mixed $priority,
        #[Assert\Sequentially([
            new Assert\Type('string', message: WarehouseBodyRules::STREET),
            new Assert\Callback(WarehouseBodyRules::STREET_VALUE),
        ])]
        public mixed $street,
        #[Assert\Sequentially([
            new Assert\Type('string', message: WarehouseBodyRules::POSTAL_CODE),
            new Assert\Callback(WarehouseBodyRules::POSTAL_CODE_VALUE),
        ])]
        public mixed $postalCode,
        #[Assert\Sequentially([
            new Assert\Type('string', message: WarehouseBodyRules::CITY),
            new Assert\Callback(WarehouseBodyRules::CITY_VALUE),
        ])]
        public mixed $city,
        #[Assert\Sequentially([
            new Assert\Type('string', message: WarehouseBodyRules::CONTACT_PERSON),
            new Assert\Callback(WarehouseBodyRules::CONTACT_PERSON_VALUE),
        ])]
        public mixed $contactPerson,
        #[Assert\Sequentially([
            new Assert\Type('string', message: WarehouseBodyRules::EMAIL),
            new Assert\Callback(WarehouseBodyRules::EMAIL_VALUE),
        ])]
        public mixed $email,
        #[Assert\Sequentially([
            new Assert\Type('string', message: WarehouseBodyRules::PHONE),
            new Assert\Callback(WarehouseBodyRules::PHONE_VALUE),
        ])]
        public mixed $phone,
        #[Assert\Sequentially([
            new Assert\NotNull(message: WarehouseBodyRules::VERSION),
            new Assert\Type('integer', message: WarehouseBodyRules::VERSION),
        ])]
        public mixed $version,
    ) {
    }
}
