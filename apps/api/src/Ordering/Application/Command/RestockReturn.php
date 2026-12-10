<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

/**
 * A staff member puts the goods of the return returnId of an order they saw at expectedVersion back on the stock: how
 * many of its pieces of each line are fit for sale (a line left out takes none) and the warehouse of Inventory they
 * come back into, with an optional note.
 */
final readonly class RestockReturn
{
    /**
     * @param list<ReturnLine> $lines
     */
    public function __construct(
        public string $orderId,
        public string $returnId,
        public int $expectedVersion,
        public string $warehouseId,
        public array $lines,
        public ?string $note,
        public string $staffId,
        public string $staffUsername,
    ) {
    }
}
