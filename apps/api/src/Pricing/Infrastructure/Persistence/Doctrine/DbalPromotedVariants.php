<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Persistence\Doctrine;

use App\Pricing\Application\Port\PromotedVariants;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * The variants of the promotions active at a moment in one statement: the promotions in the order of the index
 * (starts_at DESC, id) from the newest one, their variants along the primary key of pricing_promotion_variant, so the
 * statement stops after the first `limit` rows and never sorts.
 */
final readonly class DbalPromotedVariants implements PromotedVariants
{
    /** A moment with its microseconds, so a comparison with the whole seconds of a period is exact. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    public const string SQL = 'SELECT pv.variant_id FROM pricing_promotion p '
        .'JOIN pricing_promotion_variant pv ON pv.promotion_id = p.id '
        .'WHERE p.starts_at <= CAST(:at AS timestamptz) AND p.ends_at > CAST(:at AS timestamptz) '
        .'ORDER BY p.starts_at DESC, p.id, pv.variant_id LIMIT :limit';

    public function __construct(private Connection $connection)
    {
    }

    public function at(\DateTimeImmutable $moment, int $limit): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(self::SQL, ['at' => $moment->format(self::MOMENT), 'limit' => $limit], ['limit' => ParameterType::INTEGER]);

        // Only the promotions of variants (a category promotion has none listed); a variant may be in several active
        // promotions (R2), so the list is distinct.
        return array_values(array_unique(array_map('strtolower', $ids)));
    }
}
