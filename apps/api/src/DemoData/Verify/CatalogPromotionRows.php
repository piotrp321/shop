<?php

declare(strict_types=1);

namespace App\DemoData\Verify;

use App\DemoData\Copy\Sql;
use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Promotion\BenefitKind;
use App\Pricing\Domain\Promotion\CatalogPromotion;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionId;

/**
 * The catalog promotions that cover a variant at a moment, as rows of a query, for the checks that compare a price with the
 * effective price of its variant (the price of an order line at its placement, a variant of the search index now): one row
 * per promotion that covers the variant by a listed variant or by a category (the main or an additional one of its
 * product, or any ancestor: the path of a category names its ancestors). The best of them is chosen by the rule of Pricing
 * (EffectivePrice::best).
 */
final class CatalogPromotionRows
{
    /**
     * The columns a join adds to the select list, named with the prefix.
     */
    public static function columns(string $alias, string $prefix): string
    {
        return \sprintf(
            '%1$s.id AS %2$sid, %1$s.benefit_kind AS %2$skind, %1$s.benefit_value AS %2$svalue, %1$s.combines_with_cart AS %2$scart, %1$s.combines_with_code AS %2$scode, %1$s.combines_with_free_delivery AS %2$sfree_delivery',
            $alias,
            $prefix,
        );
    }

    private function __construct()
    {
    }

    /**
     * The join of the catalog promotions that cover the variant at the moment, one row each, or one row of nulls.
     *
     * @param string $variant the SQL expression of the id of the variant (its aliases must not start with promo_)
     * @param string $moment  the SQL expression of the moment
     * @param string $alias   the alias of the join
     */
    public static function join(string $variant, string $moment, string $alias): string
    {
        // The inner aliases (promo_*) differ from any alias of the outer query: an inner v would hide the outer v of the
        // variant expression and match every variant of the category.
        return ' LEFT JOIN LATERAL (SELECT promo_p.id, promo_p.benefit_kind, promo_p.benefit_value, promo_p.combines_with_cart, promo_p.combines_with_code, promo_p.combines_with_free_delivery FROM pricing_promotion promo_p
                                WHERE promo_p.type = \'catalog\' AND promo_p.starts_at <= '.$moment.' AND '.$moment.' < promo_p.ends_at
                                  AND (EXISTS (SELECT 1 FROM pricing_promotion_variant promo_pv WHERE promo_pv.promotion_id = promo_p.id AND promo_pv.variant_id = '.$variant.')
                                       OR (promo_p.category_id IS NOT NULL AND EXISTS (
                                            SELECT 1 FROM catalog_product_variant promo_v JOIN catalog_product promo_cp ON promo_cp.id = promo_v.product_id
                                            JOIN catalog_category promo_c ON promo_c.id = promo_cp.primary_category_id OR promo_c.id IN (SELECT promo_pc.category_id FROM catalog_product_category promo_pc WHERE promo_pc.product_id = promo_cp.id)
                                            WHERE promo_v.id = '.$variant.' AND promo_c.path LIKE \'%/\'||promo_p.category_id::text||\'/%\')))) '.$alias.' ON true';
    }

    /**
     * The promotion of a row of the join (its columns named with the prefix), null for the row of nulls.
     *
     * @param array<string, mixed> $row
     */
    public static function promotion(array $row, string $prefix): ?CatalogPromotion
    {
        if (null === $row[$prefix.'id']) {
            return null;
        }

        return new CatalogPromotion(
            PromotionId::fromString(Sql::string($row[$prefix.'id'])),
            PromotionBenefit::of(BenefitKind::from(Sql::string($row[$prefix.'kind'])), Sql::int($row[$prefix.'value'])),
            Combinations::of(DiscountType::Catalog, false, true === $row[$prefix.'cart'], true === $row[$prefix.'code'], true === $row[$prefix.'free_delivery']),
        );
    }
}
