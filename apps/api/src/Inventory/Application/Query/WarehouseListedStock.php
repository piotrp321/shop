<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Domain\Stock\AvailabilityLevel;

/**
 * The stock of a variant in the one warehouse the list is scoped to: the physical units there and their level. The
 * reservations are of the variant, not of a warehouse (docs/features/inventory/spec.md), so a warehouse has neither
 * reserved nor available units; its level tells the physical units apart, not the ones for sale.
 */
final readonly class WarehouseListedStock
{
    public function __construct(public int $physical, public string $level)
    {
    }

    public static function of(int $physical): self
    {
        return new self($physical, AvailabilityLevel::of($physical)->value);
    }
}
