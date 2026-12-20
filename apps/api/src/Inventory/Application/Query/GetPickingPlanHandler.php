<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Application\Port\WarehouseDirectory;
use App\Inventory\Domain\Reservation\ReservationKey;
use App\Inventory\Domain\Reservation\ReservationLine;
use App\Inventory\Domain\Reservation\ReservationRepository;
use App\Inventory\Domain\Reservation\ReservationStatus;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Stock\WarehouseAllocation;
use App\Inventory\Domain\Stock\WarehouseStock;
use App\Inventory\Domain\Warehouse\WarehouseId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetPickingPlanHandler
{
    public function __construct(
        private ReservationRepository $reservations,
        private WarehouseDirectory $warehouses,
    ) {
    }

    /**
     * Split by the warehouse rule (WarehouseAllocation) from the stocks as they are now, read in one query without a lock; the shipment
     * sends this plan back and the commit takes exactly it under the lock (R6).
     * The reservation and the stocks are read apart, so a line whose warehouses hold less (the reservation was
     * committed meanwhile) takes what they hold.
     *
     * @return list<PickingPlanLine> by variant id
     *
     * @throws PickingPlanNotFound
     */
    public function __invoke(GetPickingPlan $query): array
    {
        $reservation = $this->reservations->find(ReservationKey::fromString($query->reservationKey));
        if (null === $reservation || ReservationStatus::Active !== $reservation->status()) {
            throw new PickingPlanNotFound();
        }

        $stockOf = $this->warehouses->stockOf(array_map(static fn (ReservationLine $line): VariantId => $line->variantId(), $reservation->lines()));
        $plan = [];
        foreach ($reservation->lines() as $line) {
            $stocks = $stockOf[$line->variantId()->toString()] ?? [];
            $warehouses = [];
            foreach ($stocks as $stock) {
                $warehouses[$stock->warehouse->id] = $stock->warehouse;
            }
            $held = array_sum(array_map(static fn (VariantWarehouseStock $stock): int => $stock->physical, $stocks));
            $taken = 0 === $held ? [] : WarehouseAllocation::take(
                min($line->quantity(), $held),
                array_map(static fn (VariantWarehouseStock $stock): WarehouseStock => new WarehouseStock(WarehouseId::fromString($stock->warehouse->id), $stock->physical), $stocks),
            );
            $plan[] = new PickingPlanLine(
                $line->variantId()->toString(),
                $line->quantity(),
                array_map(static fn (WarehouseStock $part): PickingPlanWarehouse => new PickingPlanWarehouse($warehouses[$part->warehouseId->toString()], $part->physical), $taken),
            );
        }

        return $plan;
    }
}
