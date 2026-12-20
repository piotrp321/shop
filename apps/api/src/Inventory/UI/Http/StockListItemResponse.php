<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockListItem;

final readonly class StockListItemResponse
{
    /**
     * @param list<StockListVariantResponse> $variants
     */
    public function __construct(
        public string $productId,
        public string $name,
        public array $variants,
        public ?StockListImageResponse $image,
    ) {
    }

    public static function of(StockListItem $item): self
    {
        return new self(
            $item->productId,
            $item->name,
            array_map(StockListVariantResponse::of(...), $item->variants),
            null === $item->image ? null : new StockListImageResponse($item->image->alt, $item->image->variants),
        );
    }
}
