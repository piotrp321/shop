<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Persistence\Doctrine;

use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Promotion\BenefitKind;
use App\Pricing\Domain\Promotion\CatalogPromotion;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionId;
use App\Pricing\Domain\Promotion\PromotionPeriod;

/**
 * The columns of pricing_promotion the reads of prices select (prefix p.), and the catalog promotion of such a row.
 */
final class PromotionColumns
{
    public const string SELECT = 'p.id, p.name, p.benefit_kind, p.benefit_value, p.starts_at, p.ends_at, '
        .'p.combines_with_cart, p.combines_with_code, p.combines_with_free_delivery';

    /**
     * @param array<string, mixed> $row
     */
    public static function catalogPromotion(array $row): CatalogPromotion
    {
        \assert(\is_string($row['id']) && \is_string($row['benefit_kind']) && (null === $row['benefit_value'] || \is_int($row['benefit_value'])));

        return new CatalogPromotion(
            PromotionId::fromString($row['id']),
            PromotionBenefit::of(BenefitKind::from($row['benefit_kind']), $row['benefit_value']),
            Combinations::of(DiscountType::Catalog, false, true === $row['combines_with_cart'], true === $row['combines_with_code'], true === $row['combines_with_free_delivery']),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function period(array $row): PromotionPeriod
    {
        \assert(\is_string($row['starts_at']) && \is_string($row['ends_at']));

        return PromotionPeriod::of(new \DateTimeImmutable($row['starts_at']), new \DateTimeImmutable($row['ends_at']));
    }
}
