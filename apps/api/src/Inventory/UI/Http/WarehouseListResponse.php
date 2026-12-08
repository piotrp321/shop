<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'Every warehouse, by priority, then by code.', required: ['items'])]
final readonly class WarehouseListResponse
{
    /**
     * @param list<WarehouseResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: WarehouseResponse::class)))]
        public array $items,
    ) {
    }
}
