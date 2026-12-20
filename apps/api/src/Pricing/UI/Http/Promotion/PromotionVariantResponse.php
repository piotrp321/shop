<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Pricing\Application\Query\PromotionVariantView;

final readonly class PromotionVariantResponse
{
    public function __construct(
        public string $variantId,
        public ?string $productId,
        public ?string $productName,
        public ?string $label,
        public ?int $regularGross,
        public ?int $promotionalGross,
    ) {
    }

    public static function of(PromotionVariantView $variant): self
    {
        return new self($variant->variantId, $variant->productId, $variant->productName, $variant->label, $variant->regularGross, $variant->promotionalGross);
    }
}
