<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Transfer;

use App\Inventory\Domain\Stock\VariantId;

interface StockTransferRepository
{
    /**
     * Stores a new transfer unless a transfer with its idempotency key is stored: a transaction adding the same key
     * waits for the one that added it first, then adds nothing.
     *
     * @return int|null the number given to the transfer; null when the key belongs to a stored transfer
     */
    public function add(StockTransfer $transfer): ?int;

    /**
     * The transfer with the idempotency key, read without a lock.
     */
    public function findByKey(string $idempotencyKey): ?StockTransfer;

    /**
     * Locks the transfer until the end of the current transaction and returns it as it is once locked. A transition
     * locks the transfer before the stocks of its lines, like a reservation.
     */
    public function lock(string $id): ?StockTransfer;

    /**
     * Writes the status, the version and the steps of a transfer locked by lock() in this transaction.
     */
    public function save(StockTransfer $transfer): void;

    /**
     * @param list<VariantId> $ids
     *
     * @return list<string> the ids of the variants with a line in a created or in transit transfer
     */
    public function variantsInOpenTransfers(array $ids): array;
}
