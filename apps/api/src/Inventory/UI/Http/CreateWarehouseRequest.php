<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Domain\Warehouse\WarehouseCode;
use App\Inventory\Domain\Warehouse\WarehouseName;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/warehouses. Strict types; every key is required (RequiredKeysBody).
 */
#[OA\Schema(description: 'A new warehouse.', required: ['code', 'name', 'priority'])]
final readonly class CreateWarehouseRequest
{
    public function __construct(
        #[OA\Property(type: 'string', description: '1 to 20 letters A–Z, digits or "-" (a lower-case letter is stored upper-case), unique without regard to case; it never changes.', maxLength: WarehouseCode::MAX_LENGTH, example: 'WAW-1')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: WarehouseBodyRules::CODE),
            new Assert\Type('string', message: WarehouseBodyRules::CODE),
            new Assert\Callback(WarehouseBodyRules::CODE_VALUE),
        ])]
        public mixed $code,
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
    ) {
    }
}
