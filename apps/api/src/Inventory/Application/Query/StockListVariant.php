<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * A variant of a product in the stock list, with its stock.
 */
final readonly class StockListVariant
{
    /**
     * @param string                    $label        the values of the variant joined by ", ", empty for the default variant
     * @param ListedStock|null          $stock        null when the variant has no stock record
     * @param bool                      $matchesLevel the stock is at the level the list is filtered by; false when it is not filtered
     * @param string                    $sku          the code of the seller in Catalog, empty when there is none (the CSV export)
     * @param int                       $inTransit    the units on their way in dispatched transfers (to the warehouse of the
     *                                                list when it is scoped to one); they are not available
     * @param WarehouseListedStock|null $inWarehouse  the stock in the warehouse the list is scoped to; null when it is not
     */
    public function __construct(
        public string $variantId,
        public string $label,
        public ?ListedStock $stock,
        public bool $matchesLevel = false,
        public string $sku = '',
        public int $inTransit = 0,
        public ?WarehouseListedStock $inWarehouse = null,
    ) {
    }
}
