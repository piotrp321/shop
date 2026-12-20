<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

final readonly class WarehouseListResponse
{
    /**
     * @param list<WarehouseResponse> $items
     */
    public function __construct(
        public array $items,
    ) {
    }
}
