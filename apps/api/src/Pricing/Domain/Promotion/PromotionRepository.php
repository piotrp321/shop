<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Promotion;

use App\Pricing\Domain\Price\VariantId;

interface PromotionRepository
{
    public function find(PromotionId $id): ?Promotion;

    /**
     * Writes a new promotion (version 1) or a revised one (written at its version, checked against the stored one),
     * with its variants.
     *
     * @throws PromotionModifiedConcurrently when the stored version is not the one the promotion was read with
     */
    public function save(Promotion $promotion): void;

    public function delete(Promotion $promotion): void;

    /**
     * Whether a catalog promotion active at the moment (start ≤ moment < end) covers the variant: one listing it, or
     * one of a category among the given ones (the categories of its product with their ancestors). Q13.
     *
     * @param list<CategoryId> $categoryIds
     */
    public function isInActivePromotion(VariantId $variantId, array $categoryIds, \DateTimeImmutable $at): bool;
}
