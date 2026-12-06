<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * The warehouse a stock change happened in, as the history names it.
 */
final readonly class WarehouseRef
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
    ) {
    }
}
