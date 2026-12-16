<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * A transfer as the list of the panel shows it.
 */
final readonly class StockTransferSummary
{
    /**
     * @param string $number `MM-000123`
     * @param string $status created, in_transit, received or cancelled
     */
    public function __construct(
        public string $id,
        public string $number,
        public string $status,
        public WarehouseRef $source,
        public WarehouseRef $destination,
        public int $lineCount,
        public int $totalQuantity,
        public \DateTimeImmutable $createdAt,
        public ?string $createdBy,
    ) {
    }
}
