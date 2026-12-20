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
    /** The columns the join adds to the select list. */
    public const string COLUMNS = 'p.id AS active_id, p.benefit_kind AS active_kind, p.benefit_value AS active_value, p.combines_with_cart, p.combines_with_code, p.combines_with_free_delivery';

    private function __construct()
    {
    }

    /**
     * The join (alias p) of the catalog promotions that cover the variant at the moment, one row each, or one row of nulls.
     *
     * @param string $variant the SQL expression of the id of the variant (its aliases must not start with promo_)
     * @param string $moment  the SQL expression of the moment
     */
    public static function join(string $variant, string $moment): string
    {
        // The inner aliases (promo_*) differ from any alias of the outer query: an inner v would hide the outer v of the
        // variant expression and match every variant of the category.
        return ' LEFT JOIN LATERAL (SELECT promo_p.id, promo_p.benefit_kind, promo_p.benefit_value, promo_p.combines_with_cart, promo_p.combines_with_code, promo_p.combines_with_free_delivery FROM pricing_promotion promo_p
                                WHERE promo_p.type = \'catalog\' AND promo_p.starts_at <= '.$moment.' AND '.$moment.' < promo_p.ends_at
                                  AND (EXISTS (SELECT 1 FROM pricing_promotion_variant promo_pv WHERE promo_pv.promotion_id = promo_p.id AND promo_pv.variant_id = '.$variant.')
                                       OR (promo_p.category_id IS NOT NULL AND EXISTS (
                                            SELECT 1 FROM catalog_product_variant promo_v JOIN catalog_product promo_cp ON promo_cp.id = promo_v.product_id
                                            JOIN catalog_category promo_c ON promo_c.id = promo_cp.primary_category_id OR promo_c.id IN (SELECT promo_pc.category_id FROM catalog_product_category promo_pc WHERE promo_pc.product_id = promo_cp.id)
                                            WHERE promo_v.id = '.$variant.' AND promo_c.path LIKE \'%/\'||promo_p.category_id::text||\'/%\')))) p ON true';
    }

    /**
     * The promotion of a row of the join, null for the row of nulls.
     *
     * @param array<string, mixed> $row
     */
    public static function promotion(array $row): ?CatalogPromotion
    {
        if (null === $row['active_id']) {
            return null;
        }

        return new CatalogPromotion(
            PromotionId::fromString(Sql::string($row['active_id'])),
            PromotionBenefit::of(BenefitKind::from(Sql::string($row['active_kind'])), Sql::int($row['active_value'])),
            Combinations::of(DiscountType::Catalog, false, true === $row['combines_with_cart'], true === $row['combines_with_code'], true === $row['combines_with_free_delivery']),
        );
    }
}
