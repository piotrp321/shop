<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\PickingPlanLine;

final readonly class PickingPlanLineResponse
{
    /**
     * @param list<PickingPlanWarehouseResponse> $warehouses
     */
    public function __construct(
        public string $variantId,
        public int $quantity,
        public array $warehouses,
    ) {
    }

    public static function of(PickingPlanLine $line): self
    {
        return new self($line->variantId, $line->quantity, array_map(PickingPlanWarehouseResponse::of(...), $line->warehouses));
    }
}
