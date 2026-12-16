<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockTransferLineView;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A line of a stock transfer, with the SKU and names of the variant when the transfer was created.', required: ['variantId', 'productId', 'sku', 'productName', 'variantLabel', 'quantity'])]
final readonly class StockTransferLineResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $variantId,
        #[OA\Property(format: 'uuid')]
        public string $productId,
        #[OA\Property(description: 'Empty when the variant had no SKU.', example: 'BUT-42')]
        public string $sku,
        #[OA\Property(example: 'Buty do biegania')]
        public string $productName,
        #[OA\Property(description: 'Empty for the default variant.', example: '42')]
        public string $variantLabel,
        #[OA\Property(example: 12)]
        public int $quantity,
    ) {
    }

    public static function of(StockTransferLineView $line): self
    {
        return new self($line->variantId, $line->productId, $line->sku, $line->productName, $line->variantLabel, $line->quantity);
    }
}
