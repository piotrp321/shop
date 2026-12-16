<?php

declare(strict_types=1);

namespace App\Pricing\Application\Command;

use App\Pricing\Application\Port\CatalogCategories;
use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Promotion\BenefitKind;
use App\Pricing\Domain\Promotion\CategoryId;
use App\Pricing\Domain\Promotion\InvalidPromotion;
use App\Pricing\Domain\Promotion\Promotion;
use App\Pricing\Domain\Promotion\PromotionActor;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionId;
use App\Pricing\Domain\Promotion\PromotionModifiedConcurrently;
use App\Pricing\Domain\Promotion\PromotionNotFound;
use App\Pricing\Domain\Promotion\PromotionRepository;
use App\Pricing\Domain\Promotion\PromotionType;

/**
 * The steps the handlers of the promotion writes share. They run under the exclusive lock of the promotion writes.
 */
final class PromotionWrites
{
    /**
     * The stored promotion at the version the change is based on.
     *
     * @throws PromotionNotFound             also for an id that is no UUID
     * @throws PromotionModifiedConcurrently
     */
    public static function load(PromotionRepository $promotions, string $id, int $expectedVersion): Promotion
    {
        try {
            $promotionId = PromotionId::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new PromotionNotFound();
        }
        $promotion = $promotions->find($promotionId) ?? throw new PromotionNotFound();
        if ($promotion->version() !== $expectedVersion) {
            throw new PromotionModifiedConcurrently();
        }

        return $promotion;
    }

    /**
     * The values of the terms of a write.
     *
     * @return array{PromotionType, PromotionBenefit, list<VariantId>, CategoryId|null, int|null, Combinations}
     *
     * @throws InvalidPromotion
     */
    public static function terms(PromotionTerms $terms): array
    {
        $type = PromotionType::tryFrom($terms->type) ?? throw InvalidPromotion::type();
        $benefit = PromotionBenefit::of(BenefitKind::tryFrom($terms->benefitKind) ?? throw InvalidPromotion::benefitKind(), $terms->benefitValue);

        return [
            $type,
            $benefit,
            self::variantIds($terms->variantIds),
            null === $terms->categoryId ? null : CategoryId::fromString($terms->categoryId),
            $terms->minimumOrderGross,
            Combinations::of(
                Promotion::discountTypeOf($type, $benefit),
                $terms->combinesWithCatalog,
                $terms->combinesWithCart,
                $terms->combinesWithCode,
                $terms->combinesWithFreeDelivery,
            ),
        ];
    }

    /**
     * @throws InvalidPromotion when Catalog does not know the category of a catalog promotion
     */
    public static function assertCategoryExists(CatalogCategories $categories, ?CategoryId $categoryId): void
    {
        if (null !== $categoryId && [] === $categories->namesOf([$categoryId])) {
            throw InvalidPromotion::unknownCategory();
        }
    }

    /**
     * @param list<string> $variantIds
     *
     * @return list<VariantId>
     */
    public static function variantIds(array $variantIds): array
    {
        return array_map(VariantId::fromString(...), $variantIds);
    }

    public static function actor(?string $id, ?string $name): ?PromotionActor
    {
        return null === $id || null === $name ? null : PromotionActor::staff($id, $name);
    }
}
