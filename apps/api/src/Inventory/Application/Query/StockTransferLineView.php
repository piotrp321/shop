<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

final readonly class StockTransferLineView
{
    public function __construct(
        public string $variantId,
        public string $productId,
        public string $sku,
        public string $productName,
        public string $variantLabel,
        public int $quantity,
    ) {
    }
}
