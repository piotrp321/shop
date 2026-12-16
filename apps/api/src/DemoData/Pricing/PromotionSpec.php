<?php

declare(strict_types=1);

namespace App\DemoData\Pricing;

use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Promotion\CatalogPromotion;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionId;
use App\Pricing\Domain\Promotion\PromotionPeriod;
use App\Pricing\Domain\Promotion\PromotionType;

/**
 * A generated promotion: a row of pricing_promotion. A catalog promotion covers the listed variants
 * (pricing_promotion_variant) or a category with all its subcategories (`categoryId`, no variant rows: the scope is
 * dynamic, decision R1), a cart promotion has a minimum of the order (`minimumOrderGross`) and no scope. Every generated
 * promotion has ended before the anchor.
 */
final readonly class PromotionSpec
{
    /**
     * @param list<string> $variantIds the variants of a catalog promotion of variants, empty for the other scopes
     */
    public function __construct(
        public string $id,
        public string $name,
        public PromotionType $type,
        public PromotionBenefit $benefit,
        public PromotionPeriod $period,
        public \DateTimeImmutable $createdAt,
        public array $variantIds,
        public Combinations $combinations,
        public ?string $categoryId = null,
        public ?int $minimumOrderGross = null,
    ) {
    }

    public function isCatalog(): bool
    {
        return PromotionType::Catalog === $this->type;
    }

    public function catalogPromotion(): CatalogPromotion
    {
        return new CatalogPromotion(PromotionId::fromString($this->id), $this->benefit, $this->combinations);
    }
}
