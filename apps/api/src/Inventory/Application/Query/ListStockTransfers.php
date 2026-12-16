<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * The transfers, newest first, optionally of one status and of one warehouse (as the source or the destination).
 */
final readonly class ListStockTransfers
{
    public const int DEFAULT_PER_PAGE = 25;
    public const int MAX_PER_PAGE = 100;

    /**
     * @param string|null $status      created, in_transit, received or cancelled
     * @param string|null $warehouseId a warehouse UUID
     * @param int|null    $after       the number of the last transfer of the previous page
     */
    public function __construct(
        public ?string $status = null,
        public ?string $warehouseId = null,
        public ?int $after = null,
        public int $perPage = self::DEFAULT_PER_PAGE,
    ) {
    }
}
