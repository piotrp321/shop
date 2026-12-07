<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\PickingPlanLine;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A reserved variant and the warehouses to take it from.', required: ['variantId', 'quantity', 'warehouses'])]
final readonly class PickingPlanLineResponse
{
    /**
     * @param list<PickingPlanWarehouseResponse> $warehouses
     */
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $variantId,
        #[OA\Property(description: 'Reserved units of the variant.', minimum: 1, example: 5)]
        public int $quantity,
        #[OA\Property(
            description: 'The warehouses in the order the shipment takes from them (priority, then code). Their quantities '
                .'sum up to the line, unless the warehouses hold less now (then empty or short).',
            type: 'array',
            items: new OA\Items(ref: new Model(type: PickingPlanWarehouseResponse::class)),
        )]
        public array $warehouses,
    ) {
    }

    public static function of(PickingPlanLine $line): self
    {
        return new self($line->variantId, $line->quantity, array_map(PickingPlanWarehouseResponse::of(...), $line->warehouses));
    }
}
