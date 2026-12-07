<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * The units of a variant in each warehouse it has a row in (docs/features/warehouses/spec.md, S5).
 */
final readonly class GetVariantWarehouseStock
{
    public function __construct(public string $variantId)
    {
    }
}
