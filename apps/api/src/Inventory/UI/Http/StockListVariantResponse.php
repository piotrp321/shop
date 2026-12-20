<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockListVariant;

final readonly class StockListVariantResponse
{
    public function __construct(
        public string $variantId,
        public string $sku,
        public string $label,
        public ?ListedStockResponse $stock,
        public bool $matchesLevel,
        public int $inTransit,
        public ?WarehouseListedStockResponse $warehouse,
    ) {
    }

    public static function of(StockListVariant $variant): self
    {
        return new self($variant->variantId, $variant->sku, $variant->label, null === $variant->stock ? null : ListedStockResponse::of($variant->stock), $variant->matchesLevel, $variant->inTransit, null === $variant->inWarehouse ? null : WarehouseListedStockResponse::of($variant->inWarehouse));
    }
}
