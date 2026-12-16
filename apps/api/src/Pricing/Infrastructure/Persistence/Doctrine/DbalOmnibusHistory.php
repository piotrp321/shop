<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Persistence\Doctrine;

use App\Pricing\Application\Port\OmnibusHistory;
use App\Pricing\Domain\Money\Currency;
use App\Pricing\Domain\Money\Money;
use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Promotion\PriorPrice;
use App\Pricing\Domain\Promotion\PriorPromotion;
use Doctrine\DBAL\Connection;

/**
 * Three statements: the history of the variants since the moment with the last entry before it (the index on variant
 * and moment), the promotions listing them (the index on variant_id) and those of a category (few rows).
 */
final readonly class DbalOmnibusHistory implements OmnibusHistory
{
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    public function __construct(private Connection $connection)
    {
    }

    public function prices(array $variantIds, \DateTimeImmutable $since): array
    {
        if ([] === $variantIds) {
            return [];
        }

        // The last entry before the moment gives the price at it; the id breaks a tie within one second (the ids are
        // time-ordered, see DoctrineVariantPriceRepository).
        $rows = $this->connection->fetchAllAssociative(
            'SELECT v.variant_id, h.changed_at, h.gross_amount, h.currency FROM unnest(CAST(:ids AS uuid[])) AS v(variant_id) CROSS JOIN LATERAL ('
            .'(SELECT changed_at, id, gross_amount, currency FROM pricing_price_history '
            .'WHERE variant_id = v.variant_id AND changed_at < CAST(:since AS timestamptz) ORDER BY changed_at DESC, id DESC LIMIT 1) '
            .'UNION ALL '
            .'(SELECT changed_at, id, gross_amount, currency FROM pricing_price_history '
            .'WHERE variant_id = v.variant_id AND changed_at >= CAST(:since AS timestamptz))'
            .') h ORDER BY v.variant_id, h.changed_at, h.id',
            ['ids' => self::ids($variantIds), 'since' => $since->format(self::MOMENT)],
        );

        $prices = [];
        foreach ($rows as $row) {
            \assert(\is_string($row['variant_id']) && \is_string($row['changed_at']) && \is_int($row['gross_amount']) && \is_string($row['currency']));
            $prices[$row['variant_id']][] = new PriorPrice(
                new \DateTimeImmutable($row['changed_at'])->setTimezone(new \DateTimeZone('UTC')),
                GrossPrice::of(Money::of($row['gross_amount'], Currency::from($row['currency']))),
            );
        }

        return $prices;
    }

    public function promotions(array $variantIds, \DateTimeImmutable $since): array
    {
        if ([] === $variantIds) {
            return [[], []];
        }
        $at = $since->format(self::MOMENT);

        $ofVariants = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT pv.variant_id, '.PromotionColumns::SELECT.' FROM pricing_promotion_variant pv JOIN pricing_promotion p ON p.id = pv.promotion_id '
            .'WHERE pv.variant_id = ANY(CAST(:ids AS uuid[])) AND p.ends_at > CAST(:since AS timestamptz) ORDER BY pv.variant_id, p.starts_at, p.id',
            ['ids' => self::ids($variantIds), 'since' => $at],
        ) as $row) {
            \assert(\is_string($row['variant_id']));
            $ofVariants[$row['variant_id']][] = new PriorPromotion(PromotionColumns::period($row), PromotionColumns::catalogPromotion($row));
        }

        $ofCategories = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT p.category_id, '.PromotionColumns::SELECT." FROM pricing_promotion p WHERE p.type = 'catalog' AND p.category_id IS NOT NULL "
            .'AND p.ends_at > CAST(:since AS timestamptz) ORDER BY p.starts_at, p.id',
            ['since' => $at],
        ) as $row) {
            \assert(\is_string($row['category_id']));
            $ofCategories[] = new PriorPromotion(PromotionColumns::period($row), PromotionColumns::catalogPromotion($row), $row['category_id']);
        }

        return [$ofVariants, $ofCategories];
    }

    /**
     * A PostgreSQL array literal of validated UUIDs, bound as one parameter.
     *
     * @param list<VariantId> $variantIds
     */
    private static function ids(array $variantIds): string
    {
        return '{'.implode(',', array_map(static fn (VariantId $id): string => $id->toString(), $variantIds)).'}';
    }
}
