<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

final readonly class VariantWarehouseStockListResponse
{
    /**
     * @param list<VariantWarehouseStockResponse> $items
     */
    public function __construct(
        public array $items,
    ) {
    }
}
