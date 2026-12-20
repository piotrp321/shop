<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockTransferLineView;

final readonly class StockTransferLineResponse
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

    public static function of(StockTransferLineView $line): self
    {
        return new self($line->variantId, $line->productId, $line->sku, $line->productName, $line->variantLabel, $line->quantity);
    }
}
