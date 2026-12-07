<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Stock;

/**
 * The one rule of which warehouses a shipped quantity leaves (docs/features/warehouses/spec.md, R1): the warehouses
 * in the order given (priority, then code), each giving min(its units, what is left), until the quantity is taken.
 * Used by the commit of a reservation and by the picking plan shown before the shipment, so both split alike.
 */
final class WarehouseAllocation
{
    /**
     * @param list<WarehouseStock> $stocks the warehouses of the variant in the order they are taken from
     *
     * @return list<WarehouseStock> the quantity taken from each warehouse that gives any, in the same order
     *
     * @throws \LogicException when the warehouses hold less than the quantity
     */
    public static function take(int $quantity, array $stocks): array
    {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('The quantity must be at least 1.');
        }

        $taken = [];
        $left = $quantity;
        foreach ($stocks as $stock) {
            if (0 === $left) {
                break;
            }
            $units = min($stock->physical, $left);
            if ($units > 0) {
                $taken[] = new WarehouseStock($stock->warehouseId, $units);
                $left -= $units;
            }
        }
        if ($left > 0) {
            throw new \LogicException(\sprintf('The warehouses hold %d units less than the quantity %d.', $left, $quantity));
        }

        return $taken;
    }
}
