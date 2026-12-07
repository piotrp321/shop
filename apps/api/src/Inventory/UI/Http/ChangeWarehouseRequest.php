<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Domain\Warehouse\WarehouseName;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/warehouses/{id}. Strict types; every key is required (RequiredKeysBody). The code is
 * no key of it, so like any unknown key of a body of the panel one sent is ignored (M4).
 */
#[OA\Schema(description: 'The name and the priority of a warehouse, based on the version seen.', required: ['name', 'priority', 'version'])]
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
        #[OA\Property(type: 'integer', description: 'The `version` of the warehouse the change is based on.', example: 1)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: WarehouseBodyRules::VERSION),
            new Assert\Type('integer', message: WarehouseBodyRules::VERSION),
        ])]
        public mixed $version,
    ) {
    }
}
