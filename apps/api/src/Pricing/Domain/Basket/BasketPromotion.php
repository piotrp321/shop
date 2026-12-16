<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Basket;

use App\Pricing\Domain\Promotion\CatalogPromotion;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionId;

/**
 * The catalog promotion that gives the effective price of a line, as the quote copies it; its combinations decide
 * whether the line takes the cart discount, the code and the free delivery (R10, R11).
 */
final readonly class BasketPromotion
{
    public function __construct(
        private CatalogPromotion $promotion,
        private string $name,
    ) {
    }

    public function id(): PromotionId
    {
        return $this->promotion->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function benefit(): PromotionBenefit
    {
        return $this->promotion->benefit;
    }

    public function promotion(): CatalogPromotion
    {
        return $this->promotion;
    }
}
