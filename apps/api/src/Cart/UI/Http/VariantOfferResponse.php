<?php

declare(strict_types=1);

namespace App\Cart\UI\Http;

use App\Cart\Application\View\VariantOfferView;

final readonly class VariantOfferResponse
{
    public function __construct(
        public string $variantId,
        public string $label,
        public ?int $gross,
        public ?int $regularGross,
        public ?VariantOfferPromotionResponse $promotion,
        public string $level,
        public bool $purchasable,
    ) {
    }

    public static function of(VariantOfferView $view): self
    {
        return new self(
            $view->variantId,
            $view->label,
            $view->gross,
            $view->regularGross,
            null === $view->promotion ? null : VariantOfferPromotionResponse::of($view->promotion),
            $view->level,
            $view->purchasable,
        );
    }
}
