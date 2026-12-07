<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

use App\Inventory\Domain\Reservation\InvalidReservation;
use App\Inventory\Domain\Reservation\Reservation;
use App\Inventory\Domain\Reservation\ReservationKey;
use App\Inventory\Domain\Reservation\ReservationLine;
use App\Inventory\Domain\Reservation\ReservationRepository;
use App\Inventory\Domain\Reservation\ReservationStateConflict;
use App\Inventory\Domain\Stock\PickingPlanChanged;
use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\StockItemRepository;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Stock\WarehouseStock;
use App\Inventory\Domain\Warehouse\WarehouseId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Ends a reservation. The reservation row is locked first, so a release and a commit of the same reservation run
 * one after another and the later one sees the status the earlier one left; then the stocks of its lines are locked
 * in ascending variant id, as for a reservation. Repeating the transition the reservation already made changes
 * nothing and answers with the reservation.
 */
final readonly class ReservationTransitionHandler
{
    public function __construct(
        private ReservationRepository $reservations,
        private StockItemRepository $stock,
    ) {
    }

    /**
     * @throws InvalidReservation       for a malformed key
     * @throws ReservationNotFound
     * @throws ReservationStateConflict when the reservation is committed
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function release(ReleaseReservation $command): ReservationView
    {
        $reservation = $this->locked($command->reservationKey);
        if ($reservation->release()) {
            $this->applyToStock($reservation, false, static fn (StockItem $item, int $quantity) => $item->release($quantity, $reservation->key()));
        }

        return ReservationView::of($reservation);
    }

    /**
     * @throws InvalidReservation       for a malformed key
     * @throws ReservationNotFound
     * @throws ReservationStateConflict when the reservation is released
     * @throws PickingPlanChanged       the plan does not cover the lines exactly or takes more than a warehouse holds
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function commit(CommitReservation $command): ReservationView
    {
        $reservation = $this->locked($command->reservationKey);
        if ($reservation->commit()) {
            $plan = self::planByVariant($command->picking);
            $reserved = array_flip(array_map(static fn (ReservationLine $line): string => $line->variantId()->toString(), $reservation->lines()));
            if ([] !== array_diff_key($plan, $reserved)) {
                // The plan names a variant the reservation does not hold; a line the plan leaves out is refused by its commit.
                throw new PickingPlanChanged();
            }
            $this->applyToStock($reservation, true, static fn (StockItem $item, int $quantity) => $item->commit($quantity, $reservation->key(), $plan[$item->id()->toString()] ?? []));
        }

        return ReservationView::of($reservation);
    }

    /**
     * @param list<PickedUnits> $picking
     *
     * @return array<string, list<WarehouseStock>> the units of each variant by warehouse, keyed by the variant id
     */
    private static function planByVariant(array $picking): array
    {
        $plan = [];
        foreach ($picking as $units) {
            $plan[VariantId::fromString($units->variantId)->toString()][] = new WarehouseStock(WarehouseId::fromString($units->warehouseId), $units->quantity);
        }

        return $plan;
    }

    /**
     * @throws InvalidReservation
     * @throws ReservationNotFound
     */
    private function locked(string $key): Reservation
    {
        return $this->reservations->lock(ReservationKey::fromString($key)) ?? throw new ReservationNotFound();
    }

    /**
     * A release changes no shelf, so it locks the sums alone (docs/features/warehouses/spec.md, S8); a commit takes
     * units out of the warehouses, so it reads them too.
     *
     * @param \Closure(StockItem, int): void $change
     */
    private function applyToStock(Reservation $reservation, bool $withWarehouses, \Closure $change): void
    {
        $ids = array_map(static fn (ReservationLine $line): VariantId => $line->variantId(), $reservation->lines());
        $items = [];
        foreach ($withWarehouses ? $this->stock->lockManyWithWarehouses($ids) : $this->stock->lockMany($ids) as $item) {
            $items[$item->id()->toString()] = $item;
        }
        foreach ($reservation->lines() as $line) {
            // An active reservation holds reserved units of every line, so its stocks exist.
            $item = $items[$line->variantId()->toString()] ?? throw new \LogicException('A reserved variant has no stock.');
            $change($item, $line->quantity());
        }

        foreach ($items as $item) {
            $this->stock->save($item);
        }
        $this->reservations->save($reservation);
    }
}
