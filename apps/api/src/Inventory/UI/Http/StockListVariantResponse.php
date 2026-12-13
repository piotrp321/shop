<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockListVariant;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A variant of a product with its stock.', required: ['variantId', 'sku', 'label', 'stock', 'matchesLevel', 'inTransit', 'warehouse'])]
final readonly class StockListVariantResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $variantId,
        #[OA\Property(description: 'The SKU of the variant (the code of the seller), empty when it has none.', example: 'BID-0042')]
        public string $sku,
        #[OA\Property(description: 'The values of the variant joined by ", "; empty for the default variant of a product without variant axes.', example: 'zielony')]
        public string $label,
        #[OA\Property(description: 'The stored stock, null when the variant has no stock record (nothing on the shelf, nothing reserved).', nullable: true, allOf: [new OA\Schema(ref: new Model(type: ListedStockResponse::class))])]
        public ?ListedStockResponse $stock,
        #[OA\Property(description: 'The stock of the variant is at the level the list is filtered by (`level`); false when the list is not filtered by one.')]
        public bool $matchesLevel,
        #[OA\Property(description: 'The units on their way in dispatched transfers (to the warehouse of `warehouseId` when given); they are not available for sale.', minimum: 0)]
        public int $inTransit,
        #[OA\Property(description: 'The stock in the warehouse of `warehouseId`; null without it.', nullable: true, allOf: [new OA\Schema(ref: new Model(type: WarehouseListedStockResponse::class))])]
        public ?WarehouseListedStockResponse $warehouse,
    ) {
    }

    public static function of(StockListVariant $variant): self
    {
        return new self($variant->variantId, $variant->sku, $variant->label, null === $variant->stock ? null : ListedStockResponse::of($variant->stock), $variant->matchesLevel, $variant->inTransit, null === $variant->inWarehouse ? null : WarehouseListedStockResponse::of($variant->inWarehouse));
    }
}
