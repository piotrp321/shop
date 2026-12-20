<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Persistence\Doctrine;

use App\Pricing\Application\Port\ActivePromotion;
use App\Pricing\Application\Port\ActivePromotions;
use App\Pricing\Application\Port\CatalogCategories;
use App\Pricing\Domain\Basket\CartPromotion;
use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Promotion\Promotion;
use App\Pricing\Domain\Promotion\PromotionId;
use App\Pricing\Domain\Promotion\PromotionType;
use Doctrine\DBAL\Connection;

/**
 * Two statements on the promotions: those listing the variants (the index on variant_id) and the active ones of a
 * category (few rows). Only when one of a category is active, Catalog is asked for the categories of the products of
 * the variants with their ancestors (one statement over primary keys).
 */
final readonly class DbalActivePromotions implements ActivePromotions
{
    /** A moment with its microseconds, so a comparison with the whole seconds of a period is exact. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    public function __construct(private Connection $connection, private CatalogCategories $categories)
    {
    }

    public function at(array $variantIds, \DateTimeImmutable $moment, array $products = []): array
    {
        if ([] === $variantIds) {
            return [];
        }
        $at = $moment->format(self::MOMENT);

        $active = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT pv.variant_id, '.PromotionColumns::SELECT.' '
            .'FROM pricing_promotion_variant pv JOIN pricing_promotion p ON p.id = pv.promotion_id '
            .'WHERE pv.variant_id = ANY(CAST(:ids AS uuid[])) '
            .'AND p.starts_at <= CAST(:at AS timestamptz) AND p.ends_at > CAST(:at AS timestamptz)',
            ['ids' => '{'.implode(',', array_map(static fn (VariantId $id): string => $id->toString(), $variantIds)).'}', 'at' => $at],
        ) as $row) {
            \assert(\is_string($row['variant_id']));
            $active[$row['variant_id']][] = self::active($row);
        }

        $ofCategory = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT p.category_id, '.PromotionColumns::SELECT." FROM pricing_promotion p WHERE p.type = 'catalog' AND p.category_id IS NOT NULL "
            .'AND p.starts_at <= CAST(:at AS timestamptz) AND p.ends_at > CAST(:at AS timestamptz)',
            ['at' => $at],
        ) as $row) {
            \assert(\is_string($row['category_id']));
            $ofCategory[$row['category_id']][] = self::active($row);
        }
        if ([] !== $ofCategory) {
            foreach ($this->categories->ofVariants($variantIds, $products) as $variantId => $variant) {
                foreach ($variant['categoryIds'] as $categoryId) {
                    foreach ($ofCategory[$categoryId] ?? [] as $promotion) {
                        $active[$variantId][] = $promotion;
                    }
                }
            }
        }

        return $active;
    }

    public function cartAt(\DateTimeImmutable $moment): array
    {
        $promotions = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT p.minimum_order_gross, p.combines_with_catalog, '.PromotionColumns::SELECT." FROM pricing_promotion p WHERE p.type = 'cart' "
            .'AND p.starts_at <= CAST(:at AS timestamptz) AND p.ends_at > CAST(:at AS timestamptz) ORDER BY p.id',
            ['at' => $moment->format(self::MOMENT)],
        ) as $row) {
            \assert(\is_string($row['id']) && \is_string($row['name']) && \is_int($row['minimum_order_gross']));
            $benefit = PromotionColumns::catalogPromotion($row)->benefit;
            $own = Promotion::discountTypeOf(PromotionType::Cart, $benefit);
            $promotions[] = new CartPromotion(
                PromotionId::fromString($row['id']),
                $row['name'],
                $benefit,
                $row['minimum_order_gross'],
                Combinations::of($own, true === $row['combines_with_catalog'], true === $row['combines_with_cart'], true === $row['combines_with_code'], true === $row['combines_with_free_delivery']),
            );
        }

        return $promotions;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function active(array $row): ActivePromotion
    {
        \assert(\is_string($row['name']));

        return new ActivePromotion(PromotionColumns::catalogPromotion($row), $row['name'], PromotionColumns::period($row));
    }
}
