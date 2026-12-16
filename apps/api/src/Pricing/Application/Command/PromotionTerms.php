<?php

declare(strict_types=1);

namespace App\Pricing\Application\Command;

/**
 * What a promotion is, as a write sends it: its type, its benefit, its scope (variants or a category, only a catalog
 * promotion), the minimum of the order (only a cart promotion) and the kinds of discount it combines with (R5; the
 * flag of its own kind is ignored).
 */
final readonly class PromotionTerms
{
    /**
     * @param string       $type        `catalog` or `cart`
     * @param string       $benefitKind `percent`, `amount` or `free_delivery`
     * @param list<string> $variantIds  variant UUIDs
     */
    public function __construct(
        public string $type,
        public string $benefitKind,
        public ?int $benefitValue,
        public array $variantIds,
        public ?string $categoryId,
        public ?int $minimumOrderGross,
        public bool $combinesWithCatalog,
        public bool $combinesWithCart,
        public bool $combinesWithCode,
        public bool $combinesWithFreeDelivery,
    ) {
    }

    /**
     * A catalog promotion by a percent of a list of variants with the default combinations (the seed of the demo).
     *
     * @param list<string> $variantIds
     */
    public static function percentOfVariants(int $percentOff, array $variantIds): self
    {
        return new self('catalog', 'percent', $percentOff, $variantIds, null, null, false, true, true, true);
    }
}
