<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Domain\Warehouse\WarehouseContact;
use App\Inventory\Domain\Warehouse\WarehouseName;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/warehouses/{id}. Strict types; every key is required (RequiredKeysBody). The code is
 * no key of it, so like any unknown key of a body of the panel one sent is ignored (M4).
 */
#[OA\Schema(description: 'The name, the priority and the address and contact data of a warehouse, based on the version seen.', required: ['name', 'priority', 'street', 'postalCode', 'city', 'contactPerson', 'email', 'phone', 'version'])]
final readonly class ChangeWarehouseRequest
{
    public function __construct(
        #[OA\Property(type: 'string', description: '1 to 100 characters once trimmed of white space and invisible characters at the ends, with a visible character, without control characters or line separators.', maxLength: WarehouseName::MAX_LENGTH, example: 'Magazyn Warszawa')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: WarehouseBodyRules::NAME),
            new Assert\Type('string', message: WarehouseBodyRules::NAME),
            new Assert\Callback(WarehouseBodyRules::NAME_VALUE),
        ])]
        public mixed $name,
        #[OA\Property(type: 'integer', description: 'Shipments take units from the warehouses of a variant by ascending priority, then by code.', maximum: Warehouse::MAX_PRIORITY, minimum: 1, example: 10)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: WarehouseBodyRules::PRIORITY),
            new Assert\Type('integer', message: WarehouseBodyRules::PRIORITY),
            new Assert\Range(notInRangeMessage: WarehouseBodyRules::PRIORITY, min: 1, max: Warehouse::MAX_PRIORITY),
        ])]
        public mixed $priority,
        #[OA\Property(type: 'string', nullable: true, description: 'Street with the number, at most 200 characters once trimmed; a text empty by the rule of texts is none.', maxLength: WarehouseContact::MAX_STREET, example: 'ul. Zakopiańska 62')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: WarehouseBodyRules::STREET),
            new Assert\Callback(WarehouseBodyRules::STREET_VALUE),
        ])]
        public mixed $street,
        #[OA\Property(type: 'string', nullable: true, description: 'Postal code, at most 20 characters once trimmed; a text empty by the rule of texts is none.', maxLength: WarehouseContact::MAX_POSTAL_CODE, example: '30-418')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: WarehouseBodyRules::POSTAL_CODE),
            new Assert\Callback(WarehouseBodyRules::POSTAL_CODE_VALUE),
        ])]
        public mixed $postalCode,
        #[OA\Property(type: 'string', nullable: true, description: 'City, at most 100 characters once trimmed; a text empty by the rule of texts is none.', maxLength: WarehouseContact::MAX_CITY, example: 'Kraków')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: WarehouseBodyRules::CITY),
            new Assert\Callback(WarehouseBodyRules::CITY_VALUE),
        ])]
        public mixed $city,
        #[OA\Property(type: 'string', nullable: true, description: 'Contact person, at most 100 characters once trimmed; a text empty by the rule of texts is none.', maxLength: WarehouseContact::MAX_CONTACT_PERSON, example: 'Marek Nowicki')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: WarehouseBodyRules::CONTACT_PERSON),
            new Assert\Callback(WarehouseBodyRules::CONTACT_PERSON_VALUE),
        ])]
        public mixed $contactPerson,
        #[OA\Property(type: 'string', nullable: true, description: 'E-mail address of the contact, at most 254 characters, letter case kept; a text empty by the rule of texts is none.', maxLength: WarehouseContact::MAX_EMAIL, example: 'krakow@sklep.example')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: WarehouseBodyRules::EMAIL),
            new Assert\Callback(WarehouseBodyRules::EMAIL_VALUE),
        ])]
        public mixed $email,
        #[OA\Property(type: 'string', nullable: true, description: 'Phone of the contact, at most 30 characters: digits, spaces, "+", "-" and parentheses; a text empty by the rule of texts is none.', maxLength: WarehouseContact::MAX_PHONE, example: '+48 12 555 01 02')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: WarehouseBodyRules::PHONE),
            new Assert\Callback(WarehouseBodyRules::PHONE_VALUE),
        ])]
        public mixed $phone,
        #[OA\Property(type: 'integer', description: 'The `version` of the warehouse the change is based on.', example: 1)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: WarehouseBodyRules::VERSION),
            new Assert\Type('integer', message: WarehouseBodyRules::VERSION),
        ])]
        public mixed $version,
    ) {
    }
}
