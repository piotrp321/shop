<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory;

use App\Inventory\Domain\Stock\ReceiptKey;
use App\Inventory\Domain\Stock\ReceiptKeyReused;
use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\StockItemRepository;
use App\Inventory\Domain\Stock\StockMovement;
use App\Inventory\Domain\Stock\StockMovementType;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Stock\WarehouseStock;

/**
 * Keeps stocks like the database does: reads return fresh copies, lockOrCreate() stores a missing stock at version 0,
 * save() checks the version the stock was read with and the uniqueness of receipt keys and appends the movements.
 * Locks are only recorded (one process, nothing to wait for).
 */
final class InMemoryStockItemRepository implements StockItemRepository
{
    /** @var array<string, StockItem> */
    private array $items = [];
    /** @var array<string, array<string, WarehouseStock>> the warehouses of each variant, in the order units are taken from */
    private array $warehouses = [];
    /** @var list<StockMovement> */
    public array $movements = [];
    public int $writes = 0;
    /** @var list<list<string>> the ids of every lockMany() call, in the order given */
    public array $locks = [];
    /** @var list<list<string>> the ids of every findMany() call */
    public array $manyReads = [];
    /** @var list<list<string>> the ids of every lockManyWithWarehouses() call */
    public array $warehouseReads = [];

    public function lockMany(array $ids): array
    {
        $this->locks[] = array_map(static fn (VariantId $id): string => $id->toString(), $ids);
        $found = $this->found($ids, false);
        usort($found, static fn (StockItem $a, StockItem $b): int => strcmp($a->id()->toString(), $b->id()->toString()));

        return $found;
    }

    public function lockManyWithWarehouses(array $ids): array
    {
        $this->locks[] = array_map(static fn (VariantId $id): string => $id->toString(), $ids);
        $this->warehouseReads[] = end($this->locks);
        $found = $this->found($ids, true);
        usort($found, static fn (StockItem $a, StockItem $b): int => strcmp($a->id()->toString(), $b->id()->toString()));

        return $found;
    }

    public function lockOrCreate(VariantId $id): StockItem
    {
        $this->items[$id->toString()] ??= StockItem::unstored($id);

        return $this->lockManyWithWarehouses([$id])[0];
    }

    public function findReceipt(ReceiptKey $key): ?StockMovement
    {
        foreach ($this->movements as $movement) {
            if (StockMovementType::Receipt === $movement->type() && $key->toString() === $movement->reference()) {
                return $movement;
            }
        }

        return null;
    }

    public function findMany(array $ids): array
    {
        $this->manyReads[] = array_map(static fn (VariantId $id): string => $id->toString(), $ids);

        return $this->found($ids, false);
    }

    public function save(StockItem ...$items): void
    {
        foreach ($items as $item) {
            $this->saveOne($item);
        }
    }

    private function saveOne(StockItem $item): void
    {
        $movements = $item->releaseMovements();
        if ([] === $movements) {
            return;
        }
        $stored = $this->items[$item->id()->toString()] ?? throw new \LogicException('Only a stored stock can be saved.');
        if ($item->version() - 1 !== $stored->version()) {
            throw new \LogicException('The stock was changed without its lock.');
        }

        // The unique index of receipt keys.
        foreach ($movements as $movement) {
            if (StockMovementType::Receipt === $movement->type() && null !== $this->findReceipt(ReceiptKey::fromString((string) $movement->reference()))) {
                throw new ReceiptKeyReused();
            }
        }

        $warehouses = $this->warehouses[$item->id()->toString()] ?? [];
        foreach ($item->releaseWarehouseChanges() as $changed) {
            $warehouses[$changed->warehouseId->toString()] = $changed;
        }
        $this->warehouses[$item->id()->toString()] = $warehouses;
        $this->items[$item->id()->toString()] = $this->copy($item, false);
        array_push($this->movements, ...$movements);
        ++$this->writes;
    }

    /**
     * Stores a stock as if it had been saved earlier, without movements: its physical units in the main warehouse of
     * the tests unless the warehouses (in the order units are taken from) are given.
     *
     * @param list<WarehouseStock>|null $warehouses
     */
    public function store(string $variantId, int $physical, int $reserved = 0, int $version = 1, ?array $warehouses = null): void
    {
        $warehouses ??= TestWarehouses::allInMain($physical);
        $this->items[$variantId] = StockItem::reconstitute(VariantId::fromString($variantId), $physical, $reserved, $version, new \DateTimeImmutable('2026-11-01 10:00:00+00:00'));
        $this->warehouses[$variantId] = [];
        foreach ($warehouses as $warehouse) {
            $this->warehouses[$variantId][$warehouse->warehouseId->toString()] = $warehouse;
        }
    }

    public function stored(string $variantId): ?StockItem
    {
        $stored = $this->items[$variantId] ?? null;

        return null === $stored ? null : $this->copy($stored, true);
    }

    /**
     * @return array{array<string, StockItem>, list<StockMovement>, int, array<string, array<string, WarehouseStock>>}
     */
    public function snapshot(): array
    {
        return [$this->items, $this->movements, $this->writes, $this->warehouses];
    }

    /**
     * @param array{array<string, StockItem>, list<StockMovement>, int, array<string, array<string, WarehouseStock>>} $snapshot
     */
    public function restore(array $snapshot): void
    {
        [$this->items, $this->movements, $this->writes, $this->warehouses] = $snapshot;
    }

    /**
     * @param list<VariantId> $ids
     *
     * @return list<StockItem>
     */
    private function found(array $ids, bool $withWarehouses): array
    {
        $found = [];
        foreach ($ids as $id) {
            $stored = $this->items[$id->toString()] ?? null;
            if (null !== $stored) {
                $found[] = $this->copy($stored, $withWarehouses);
            }
        }

        return $found;
    }

    private function copy(StockItem $item, bool $withWarehouses): StockItem
    {
        $warehouses = $withWarehouses ? array_values($this->warehouses[$item->id()->toString()] ?? []) : null;

        return StockItem::reconstitute($item->id(), $item->physical(), $item->reserved(), $item->version(), $item->updatedAt(), $warehouses);
    }
}
