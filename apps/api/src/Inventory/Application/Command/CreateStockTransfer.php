<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

/**
 * Creates a transfer of units from one warehouse to another (docs/features/stock-transfers/spec.md, A1). Nothing
 * leaves a shelf until the dispatch. The idempotency key makes the command idempotent: sending it again with the same
 * warehouses, lines and note answers with the transfer created first.
 */
final readonly class CreateStockTransfer
{
    /**
     * @param string                                        $transferId     the UUID of a new transfer
     * @param string                                        $idempotencyKey the `Idempotency-Key` of the request
     * @param list<array{variantId: string, quantity: int}> $lines          1 to 1000, a variant once, 1 to 1 000 000 units
     * @param string                                        $actorName      the staff member from the token
     */
    public function __construct(
        public string $transferId,
        public string $idempotencyKey,
        public string $sourceWarehouseId,
        public string $destinationWarehouseId,
        public array $lines,
        public ?string $note,
        public string $actorName,
    ) {
    }
}
