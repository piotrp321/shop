<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

/**
 * A staff member puts the goods of a returned order they saw at expectedVersion back on the stock: how many pieces of
 * each line are fit for sale (a line left out takes none) and the warehouse of Inventory they come back into, with an
 * optional note.
 */
final readonly class RestockReturn
{
    /**
     * @param list<RestockReturnLine> $lines
     */
    public function __construct(
        public string $orderId,
        public int $expectedVersion,
        public string $warehouseId,
        public array $lines,
        public ?string $note,
        public string $staffId,
        public string $staffUsername,
    ) {
    }
}
