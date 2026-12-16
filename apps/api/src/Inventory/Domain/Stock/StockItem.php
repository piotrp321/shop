<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Stock;

use App\Inventory\Domain\Reservation\ReservationKey;
use App\Inventory\Domain\Warehouse\WarehouseId;

/**
 * The stock of one variant in whole units: physical (on the shelves of all warehouses) and reserved (promised to
 * active reservations, not to a warehouse). Available = physical − reserved is computed, never stored.
 *
 * The physical units of each warehouse are part of the stock, read only by the operations that change them: a receipt
 * and a correction (into one warehouse) and a commit (out of the warehouses of the picking plan of the shipment).
 * A reservation and a release change no shelf, so they run on the sums alone and read no warehouse
 * (docs/features/warehouses/spec.md, S8).
 *
 * Invariant: 0 ≤ reserved ≤ physical ≤ 1 000 000; with the warehouses read, physical is their sum and each is ≥ 0. Every change records one movement with the state after it. The
 * version is the one the state will have once saved: the changes made before the next save share one version step,
 * as they are saved by one write. Version 0 is a stock that no change was saved for yet. An operation that changes
 * the availability level records StockLevelChanged; the changes before the next save share one event, with the level
 * and the source of the last change of the level.
 *
 * All operations are serialised by a row lock (see StockItemRepository::lockMany), not by the version; a correction
 * from the panel also checks the version of the view it is based on (the handler does).
 */
final class StockItem
{
    public const int MAX_PHYSICAL = 1_000_000;
    public const int MAX_RECEIPT = 100_000;

    /** @var list<StockMovement> */
    private array $unsavedMovements = [];

    private ?StockLevelChanged $unsavedLevelChange = null;

    /** @var array<string, WarehouseStock>|null the warehouses in the order they are taken from; null when not read */
    private ?array $warehouses;

    /** @var array<string, true> the warehouses changed since the last releaseWarehouseChanges() */
    private array $changedWarehouses = [];

    /**
     * @param list<WarehouseStock>|null $warehouses
     */
    private function __construct(
        private readonly VariantId $id,
        private int $physical,
        private int $reserved,
        private int $version,
        private \DateTimeImmutable $updatedAt,
        ?array $warehouses,
    ) {
        self::guard($physical, $reserved);
        if (null === $warehouses) {
            $this->warehouses = null;

            return;
        }

        $this->warehouses = [];
        $sum = 0;
        foreach ($warehouses as $stock) {
            if ($stock->physical < 0) {
                throw new StockInvariantViolation('The physical units of a warehouse cannot be negative.');
            }
            $this->warehouses[$stock->warehouseId->toString()] = $stock;
            $sum += $stock->physical;
        }
        if ($sum !== $physical) {
            // Never healed here: a stock whose warehouses disagree with its sum was written around this aggregate.
            throw new StockInvariantViolation(\sprintf('The warehouses of variant %s hold %d units, its stock says %d.', $id->toString(), $sum, $physical));
        }
    }

    /**
     * Restores a stored stock without recording movements: with its warehouses (in the order they are taken from)
     * for an operation that changes the shelf, or without them (null) for a reservation and a release.
     *
     * @param list<WarehouseStock>|null $warehouses
     *
     * @throws StockInvariantViolation when the state breaks the invariant, also when the warehouses do not sum up to
     *                                 physical
     */
    public static function reconstitute(VariantId $id, int $physical, int $reserved, int $version, \DateTimeImmutable $updatedAt, ?array $warehouses = null): self
    {
        return new self($id, $physical, $reserved, $version, $updatedAt, $warehouses);
    }

    /**
     * The stock of a variant that has no stored stock: nothing on the shelf of any warehouse, nothing reserved,
     * version 0.
     */
    public static function unstored(VariantId $id): self
    {
        return new self($id, 0, 0, 0, new \DateTimeImmutable(), []);
    }

    /**
     * Puts a delivered quantity on the shelf of the warehouse.
     *
     * @throws InvalidStockQuantity       when the quantity is not 1 to 100 000
     * @throws PhysicalStockLimitExceeded when physical would exceed 1 000 000; nothing changes
     */
    public function receive(WarehouseId $warehouse, int $quantity, ReceiptKey $key, StockNote $note, StockChangeOrigin $origin): void
    {
        $this->requireWarehouses();
        if ($quantity < 1 || $quantity > self::MAX_RECEIPT) {
            throw InvalidStockQuantity::receipt();
        }
        if ($this->physical + $quantity > self::MAX_PHYSICAL) {
            throw new PhysicalStockLimitExceeded();
        }

        $this->record(StockMovementType::Receipt, $quantity, 0, null, $note, $key->toString(), $origin, $warehouse);
    }

    /**
     * Sets the physical units of the warehouse to what was counted on its shelf. Counting what the warehouse already
     * has changes nothing: no movement, no new version.
     *
     * @return bool whether the stock changed
     *
     * @throws InvalidStockQuantity       when the count is not 0 to 1 000 000
     * @throws InvalidStockNote           when the reason needs a note and there is none
     * @throws CorrectionBelowReserved    when all warehouses would hold less than is reserved; nothing changes
     * @throws PhysicalStockLimitExceeded when physical would exceed 1 000 000; nothing changes
     */
    public function correct(WarehouseId $warehouse, int $counted, CorrectionReason $reason, StockNote $note, StockChangeOrigin $origin): bool
    {
        $before = $this->physicalIn($warehouse);
        if ($counted < 0 || $counted > self::MAX_PHYSICAL) {
            throw InvalidStockQuantity::count();
        }
        if ($reason->requiresNote() && $note->isEmpty()) {
            throw InvalidStockNote::requiredForOtherReason();
        }
        if ($counted === $before) {
            return false;
        }
        $physical = $this->physical + $counted - $before;
        if ($physical < $this->reserved) {
            throw new CorrectionBelowReserved($this->reserved);
        }
        if ($physical > self::MAX_PHYSICAL) {
            throw new PhysicalStockLimitExceeded();
        }

        $this->record(StockMovementType::Correction, $counted - $before, 0, $reason->value, $note, null, $origin, $warehouse);

        return true;
    }

    /**
     * The physical units of the warehouse; 0 for a warehouse the variant has no units in.
     */
    public function physicalIn(WarehouseId $warehouse): int
    {
        $this->requireWarehouses();

        return isset($this->warehouses[$warehouse->toString()]) ? $this->warehouses[$warehouse->toString()]->physical : 0;
    }

    /**
     * @return list<WarehouseStock> the warehouses the variant has a row in, in the order they are taken from
     */
    public function warehouses(): array
    {
        $this->requireWarehouses();

        return array_values($this->warehouses ?? []);
    }

    /**
     * @return list<WarehouseStock> the warehouses changed since the last call, with their units now
     */
    public function releaseWarehouseChanges(): array
    {
        $changed = [];
        foreach (array_keys($this->changedWarehouses) as $id) {
            $changed[] = $this->warehouses[$id] ?? throw new \LogicException('A changed warehouse is not read.');
        }
        $this->changedWarehouses = [];

        return $changed;
    }

    /**
     * @throws StockShortage when less than the quantity is available; nothing changes
     */
    public function reserve(int $quantity, ReservationKey $key): void
    {
        self::requirePositive($quantity);
        if ($this->available() < $quantity) {
            throw new StockShortage($this->id, $quantity, $this->available());
        }

        $this->apply(StockMovementType::Reservation, 0, $quantity, $key);
    }

    /**
     * Gives back a reserved quantity.
     *
     * @throws StockInvariantViolation when less than the quantity is reserved
     */
    public function release(int $quantity, ReservationKey $key): void
    {
        self::requirePositive($quantity);

        $this->apply(StockMovementType::Release, 0, -$quantity, $key);
    }

    /**
     * Takes a reserved quantity off the shelves exactly as the picking plan of the shipment says (docs/features/warehouses/spec.md,
     * R6): it leaves both physical and reserved, one movement for each warehouse of the plan.
     *
     * @param list<WarehouseStock> $plan the units taken from each warehouse; a warehouse may appear more than once
     *
     * @throws StockInvariantViolation when less than the quantity is reserved
     * @throws PickingPlanChanged      when the plan does not take exactly the quantity, or takes more from a warehouse
     *                                 than it holds; nothing changes
     */
    public function commit(int $quantity, ReservationKey $key, array $plan): void
    {
        self::requirePositive($quantity);
        $this->requireWarehouses();
        if ($quantity > $this->reserved) {
            throw new StockInvariantViolation('A commit cannot take more than is reserved.');
        }

        $taken = [];
        foreach ($plan as $units) {
            if ($units->physical < 1) {
                throw new PickingPlanChanged();
            }
            $id = $units->warehouseId->toString();
            $taken[$id] = new WarehouseStock($units->warehouseId, ($taken[$id]->physical ?? 0) + $units->physical);
        }
        if (array_sum(array_map(static fn (WarehouseStock $units): int => $units->physical, $taken)) !== $quantity) {
            throw new PickingPlanChanged();
        }
        foreach ($taken as $units) {
            if ($units->physical > $this->physicalIn($units->warehouseId)) {
                throw new PickingPlanChanged();
            }
        }

        foreach ($taken as $units) {
            $this->record(StockMovementType::Commit, -$units->physical, -$units->physical, null, StockNote::none(), $key->toString(), StockChangeOrigin::system(), $units->warehouseId);
        }
    }

    /**
     * The units a transfer can take out of the warehouse: those on its shelf, but no more than are available, so the
     * stock keeps every reserved unit (docs/features/stock-transfers/spec.md, T2).
     */
    public function transferableFrom(WarehouseId $warehouse): int
    {
        return max(0, min($this->physicalIn($warehouse), $this->available()));
    }

    /**
     * Takes units of a transfer out of the warehouse: they leave the physical stock until the transfer is received or
     * cancelled.
     *
     * @throws StockShortage when the warehouse cannot give the quantity (see transferableFrom()); nothing changes
     */
    public function transferOut(WarehouseId $warehouse, int $quantity, string $reference, StockChangeOrigin $origin): void
    {
        self::requirePositive($quantity);
        if ($this->transferableFrom($warehouse) < $quantity) {
            throw new StockShortage($this->id, $quantity, $this->transferableFrom($warehouse));
        }

        $this->record(StockMovementType::TransferOut, -$quantity, 0, null, StockNote::none(), $reference, $origin, $warehouse);
    }

    /**
     * Puts units of a transfer on the shelf of the warehouse: the destination, or the source of a cancelled transfer.
     *
     * @throws PhysicalStockLimitExceeded when physical would exceed 1 000 000; nothing changes
     */
    public function transferIn(WarehouseId $warehouse, int $quantity, string $reference, StockChangeOrigin $origin): void
    {
        self::requirePositive($quantity);
        $this->requireWarehouses();
        if ($this->physical + $quantity > self::MAX_PHYSICAL) {
            throw new PhysicalStockLimitExceeded();
        }

        $this->record(StockMovementType::TransferIn, $quantity, 0, null, StockNote::none(), $reference, $origin, $warehouse);
    }

    public function available(): int
    {
        return $this->physical - $this->reserved;
    }

    /**
     * @return list<StockMovement> the movements recorded since the last call, oldest first
     */
    public function releaseMovements(): array
    {
        $movements = $this->unsavedMovements;
        $this->unsavedMovements = [];

        return $movements;
    }

    /**
     * @return list<StockLevelChanged> the level change recorded since the last call (at most one), then nothing
     */
    public function releaseEvents(): array
    {
        $change = $this->unsavedLevelChange;
        $this->unsavedLevelChange = null;

        return null === $change ? [] : [$change];
    }

    public function id(): VariantId
    {
        return $this->id;
    }

    public function physical(): int
    {
        return $this->physical;
    }

    public function reserved(): int
    {
        return $this->reserved;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Operations of the reservation port, so the movement has the system as its origin and the reservation key as
     * its reference.
     */
    private function apply(StockMovementType $type, int $physicalDelta, int $reservedDelta, ReservationKey $key): void
    {
        $this->record($type, $physicalDelta, $reservedDelta, null, StockNote::none(), $key->toString(), StockChangeOrigin::system());
    }

    private function record(StockMovementType $type, int $physicalDelta, int $reservedDelta, ?string $reason, StockNote $note, ?string $reference, StockChangeOrigin $origin, ?WarehouseId $warehouse = null): void
    {
        $physical = $this->physical + $physicalDelta;
        $reserved = $this->reserved + $reservedDelta;
        self::guard($physical, $reserved);
        if (null !== $warehouse) {
            $units = $this->physicalIn($warehouse) + $physicalDelta;
            if ($units < 0) {
                throw new StockInvariantViolation('The physical units of a warehouse cannot be negative.');
            }
            $this->warehouses[$warehouse->toString()] = new WarehouseStock($warehouse, $units);
            $this->changedWarehouses[$warehouse->toString()] = true;
        }
        $levelBefore = AvailabilityLevel::of($this->available());

        if ([] === $this->unsavedMovements) {
            ++$this->version;
        }
        $this->physical = $physical;
        $this->reserved = $reserved;
        $this->updatedAt = new \DateTimeImmutable();
        $this->unsavedMovements[] = new StockMovement(
            $this->id,
            $type,
            $physicalDelta,
            $reservedDelta,
            $physical,
            $reserved,
            $reason,
            $note->toNullableString(),
            $reference,
            $origin,
            $this->updatedAt,
            $warehouse,
        );

        $level = AvailabilityLevel::of($this->available());
        if ($level !== $levelBefore) {
            // Several changes before the next save are one event from the saved level, none when they return to it.
            $saved = $this->unsavedLevelChange->previousLevel ?? $levelBefore;
            $this->unsavedLevelChange = $level === $saved ? null : new StockLevelChanged($this->id->toString(), $level, $origin->source(), $this->updatedAt, $saved);
        }
    }

    private function requireWarehouses(): void
    {
        if (null === $this->warehouses) {
            throw new \LogicException('The operation changes the shelf: read the stock with its warehouses.');
        }
    }

    private static function guard(int $physical, int $reserved): void
    {
        if ($reserved < 0 || $reserved > $physical || $physical > self::MAX_PHYSICAL) {
            throw new StockInvariantViolation(\sprintf('A stock must keep 0 ≤ reserved ≤ physical ≤ %d.', self::MAX_PHYSICAL));
        }
    }

    private static function requirePositive(int $quantity): void
    {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('The quantity must be at least 1.');
        }
    }
}
