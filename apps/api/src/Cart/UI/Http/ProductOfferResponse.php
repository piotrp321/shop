<?php

declare(strict_types=1);

namespace App\Cart\UI\Http;

use App\Cart\Application\View\ProductOfferView;
use App\Cart\Application\View\VariantOfferView;

final readonly class ProductOfferResponse
{
    /**
     * @param list<string>               $variantAxes
     * @param list<VariantOfferResponse> $variants
     */
    public function __construct(
        public string $productId,
        public array $variantAxes,
        public ?int $fromGross,
        public ?FromPromotionResponse $fromPromotion,
        public bool $hasPriceRange,
        public string $currency,
        public string $level,
        public array $variants,
    ) {
    }

    public static function of(ProductOfferView $view): self
    {
        return new self(
            $view->productId,
            $view->variantAxes,
            $view->fromGross,
            null === $view->fromPromotion ? null : FromPromotionResponse::of($view->fromPromotion),
            $view->hasPriceRange,
            $view->currency,
            $view->level,
            array_map(static fn (VariantOfferView $variant): VariantOfferResponse => VariantOfferResponse::of($variant), $view->variants),
        );
    }
}
