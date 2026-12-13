<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory;

use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Domain\Warehouse\WarehouseCode;
use App\Inventory\Domain\Warehouse\WarehouseCodeTaken;
use App\Inventory\Domain\Warehouse\WarehouseContact;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Inventory\Domain\Warehouse\WarehouseModifiedConcurrently;
use App\Inventory\Domain\Warehouse\WarehouseName;
use App\Inventory\Domain\Warehouse\WarehouseRepository;

/**
 * The warehouses of the unit tests: the main and the second warehouse of TestWarehouses exist from the start.
 */
final class InMemoryWarehouseRepository implements WarehouseRepository
{
    /** @var array<string, Warehouse> */
    public array $warehouses = [];

    public function __construct()
    {
        $this->warehouses[TestWarehouses::MAIN] = Warehouse::create(TestWarehouses::main(), WarehouseCode::fromString('GLOWNY'), WarehouseName::fromString('Magazyn główny'), 1, WarehouseContact::none());
        $this->warehouses[TestWarehouses::SECOND] = Warehouse::create(TestWarehouses::second(), WarehouseCode::fromString('WAW'), WarehouseName::fromString('Magazyn Warszawa'), 2, WarehouseContact::none());
    }

    public function add(Warehouse $warehouse): void
    {
        foreach ($this->warehouses as $stored) {
            if ($stored->code()->toString() === $warehouse->code()->toString()) {
                throw new WarehouseCodeTaken();
            }
        }
        $this->warehouses[$warehouse->id()->toString()] = clone $warehouse;
    }

    public function lock(WarehouseId $id): ?Warehouse
    {
        $stored = $this->warehouses[$id->toString()] ?? null;

        return null === $stored ? null : clone $stored;
    }

    public function save(Warehouse $warehouse): void
    {
        $stored = $this->warehouses[$warehouse->id()->toString()] ?? null;
        if (null === $stored || $stored->version() !== $warehouse->version() - 1) {
            throw new WarehouseModifiedConcurrently();
        }
        $this->warehouses[$warehouse->id()->toString()] = clone $warehouse;
    }

    public function exists(WarehouseId $id): bool
    {
        return isset($this->warehouses[$id->toString()]);
    }

    public function lockAndCount(): int
    {
        return \count($this->warehouses);
    }
}
