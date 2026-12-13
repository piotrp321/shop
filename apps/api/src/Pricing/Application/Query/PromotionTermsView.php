<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Domain\Promotion\Promotion;

/**
 * What a promotion is, as the panel shows it: its type, benefit, category (with its name from Catalog, null when it
 * is gone), minimum and combinations.
 */
final readonly class PromotionTermsView
{
    public function __construct(
        public string $type,
        public string $benefitKind,
        public ?int $benefitValue,
        public ?string $categoryId,
        public ?string $categoryName,
        public ?int $minimumOrderGross,
        public bool $combinesWithCatalog,
        public bool $combinesWithCart,
        public bool $combinesWithCode,
        public bool $combinesWithFreeDelivery,
    ) {
    }

    public static function of(Promotion $promotion, ?string $categoryName): self
    {
        $combinations = $promotion->combinations();

        return new self(
            $promotion->type()->value,
            $promotion->benefit()->kind()->value,
            $promotion->benefit()->value(),
            $promotion->categoryId()?->toString(),
            $categoryName,
            $promotion->minimumOrderGross(),
            $combinations->catalog,
            $combinations->cart,
            $combinations->code,
            $combinations->freeDelivery,
        );
    }

    public function withCategoryName(?string $name): self
    {
        return new self(
            $this->type, $this->benefitKind, $this->benefitValue, $this->categoryId, $name, $this->minimumOrderGross,
            $this->combinesWithCatalog, $this->combinesWithCart, $this->combinesWithCode, $this->combinesWithFreeDelivery,
        );
    }
}
