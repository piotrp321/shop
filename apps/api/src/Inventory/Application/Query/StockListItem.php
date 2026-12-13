<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Application\Port\ProductThumbnail;

/**
 * A product of the stock list with its variants.
 */
final readonly class StockListItem
{
    /**
     * @param list<StockListVariant> $variants in presentation order
     * @param ProductThumbnail|null  $image    the first image of the product in the `thumbnail` size
     */
    public function __construct(
        public string $productId,
        public string $name,
        public array $variants,
        public ?ProductThumbnail $image = null,
    ) {
    }
}
