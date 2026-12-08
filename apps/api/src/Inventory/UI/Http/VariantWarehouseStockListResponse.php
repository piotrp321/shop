<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The warehouses a variant has units in (a row of 0 too), by priority, then by code.', required: ['items'])]
final readonly class VariantWarehouseStockListResponse
{
    /**
     * @param list<VariantWarehouseStockResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: VariantWarehouseStockResponse::class)))]
        public array $items,
    ) {
    }
}
