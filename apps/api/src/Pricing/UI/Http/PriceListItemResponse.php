<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http;

use App\Pricing\Application\Query\PriceListItem;

final readonly class PriceListItemResponse
{
    /**
     * @param list<PriceListVariantResponse> $variants
     */
    public function __construct(
        public string $productId,
        public string $name,
        public string $taxClass,
        public int $applicableVatRate,
        public array $variants,
    ) {
    }

    public static function of(PriceListItem $item): self
    {
        return new self(
            $item->productId,
            $item->name,
            $item->taxClass,
            $item->applicableVatRate,
            array_map(PriceListVariantResponse::of(...), $item->variants),
        );
    }
}
