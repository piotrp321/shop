<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Warehouse;

interface WarehouseRepository
{
    /**
     * Stores a new warehouse. Must run inside a transaction.
     *
     * @throws WarehouseCodeTaken when a warehouse has the code (whatever its letter case), also one stored by a
     *                            concurrent transaction
     */
    public function add(Warehouse $warehouse): void;

    /**
     * Locks the warehouse until the end of the transaction and returns it; null when there is none.
     */
    public function lock(WarehouseId $id): ?Warehouse;

    /**
     * Writes a warehouse locked by lock() at its version.
     */
    public function save(Warehouse $warehouse): void;

    public function exists(WarehouseId $id): bool;

    /**
     * Serialises the creation of warehouses until the end of the transaction (a transaction-level advisory lock), so
     * the count of a creation cannot be passed by a concurrent one, then counts them.
     */
    public function lockAndCount(): int;
}
