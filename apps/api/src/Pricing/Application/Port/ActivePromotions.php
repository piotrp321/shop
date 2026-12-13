<?php

declare(strict_types=1);

namespace App\Pricing\Application\Port;

use App\Pricing\Domain\Basket\CartPromotion;
use App\Pricing\Domain\Price\VariantId;

/**
 * The catalog promotions that apply to variants at a moment, read straight from the store (the effective price is
 * computed at read time, decision A2): those that list the variant and those of a category that holds its product at
 * that moment, directly or through a subcategory (the scope of a category is never stored as variants, R1).
 */
interface ActivePromotions
{
    /**
     * One read of the promotions of the variants and, only when a promotion of a category is active, one read of the
     * categories of their products.
     *
     * @param list<VariantId> $variantIds 1 to 4800 distinct ids
     *
     * @return array<string, non-empty-list<ActivePromotion>> by variant id, only the variants with a promotion active
     *                                                        at the moment (start ≤ moment < end)
     */
    public function at(array $variantIds, \DateTimeImmutable $moment): array;

    /**
     * The cart promotions active at the moment (few rows, a partial index), ordered by id.
     *
     * @return list<CartPromotion>
     */
    public function cartAt(\DateTimeImmutable $moment): array;
}
