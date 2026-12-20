<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http;

use App\Pricing\Application\Query\PriceListVariant;

final readonly class PriceListVariantResponse
{
    public function __construct(
        public string $variantId,
        public string $label,
        public ?ListedPriceResponse $price,
    ) {
    }

    public static function of(PriceListVariant $variant): self
    {
        return new self($variant->variantId, $variant->label, null === $variant->price ? null : ListedPriceResponse::of($variant->price));
    }
}
