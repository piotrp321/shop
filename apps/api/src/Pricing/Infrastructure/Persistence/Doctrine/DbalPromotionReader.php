<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Persistence\Doctrine;

use App\Pricing\Application\Port\ListedPromotion;
use App\Pricing\Application\Port\PromotionFilter;
use App\Pricing\Application\Port\PromotionReader;
use App\Pricing\Application\Query\PromotionCursor;
use App\Pricing\Application\Query\PromotionTermsView;
use App\Pricing\Domain\Promotion\PromotionStatus;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * The list of promotions straight from the tables, along the index (starts_at DESC, id) with a keyset cursor; the
 * status is a condition on the period at now, the type a comparison and the name a case-insensitive part of it (a
 * scan of the promotions, of which a shop has hundreds, so no index). The variants are counted per promotion of the page. The export reads by
 * the primary key, only the promotions created at or before the start of the job.
 */
final readonly class DbalPromotionReader implements PromotionReader
{
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    public function __construct(private Connection $connection, private BoundedCounter $counter)
    {
    }

    public function page(PromotionFilter $filter, \DateTimeImmutable $now, ?PromotionCursor $after, int $limit): array
    {
        [$conditions, $parameters] = self::filter($filter, $now);
        $parameters['limit'] = $limit;
        if (null !== $after) {
            $conditions[] = '(p.starts_at < CAST(:afterStartsAt AS timestamptz) OR (p.starts_at = CAST(:afterStartsAt AS timestamptz) AND p.id > CAST(:afterId AS uuid)))';
            $parameters['afterStartsAt'] = $after->startsAt->format(self::MOMENT);
            $parameters['afterId'] = $after->id;
        }

        return $this->rows($conditions, $parameters, 'p.starts_at DESC, p.id');
    }

    public function exportPage(PromotionFilter $filter, \DateTimeImmutable $startedAt, ?string $afterId, int $limit): array
    {
        [$conditions, $parameters] = self::filter($filter, $startedAt);
        $conditions[] = 'p.created_at <= CAST(:startedAt AS timestamptz)';
        $parameters['startedAt'] = $startedAt->format(self::MOMENT);
        $parameters['limit'] = $limit;
        if (null !== $afterId) {
            $conditions[] = 'p.id > CAST(:afterId AS uuid)';
            $parameters['afterId'] = $afterId;
        }

        return $this->rows($conditions, $parameters, 'p.id');
    }

    public function count(PromotionFilter $filter, \DateTimeImmutable $now): BoundedCount
    {
        [$conditions, $parameters] = self::filter($filter, $now);

        return $this->counter->count('pricing_promotion p', $conditions, $parameters);
    }

    /**
     * The promotions of the conditions in the order, with their variants counted; the parameters hold the limit.
     *
     * @param list<string>         $conditions
     * @param array<string, mixed> $parameters
     *
     * @return list<ListedPromotion>
     */
    private function rows(array $conditions, array $parameters, string $order): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT p.id, p.name, p.type, p.benefit_kind, p.benefit_value, p.category_id, p.minimum_order_gross, '
            .'p.combines_with_catalog, p.combines_with_cart, p.combines_with_code, p.combines_with_free_delivery, p.starts_at, p.ends_at, p.version, '
            .'(SELECT count(*) FROM pricing_promotion_variant pv WHERE pv.promotion_id = p.id) AS variant_count '
            .'FROM pricing_promotion p'
            .([] === $conditions ? '' : ' WHERE '.implode(' AND ', $conditions))
            .' ORDER BY '.$order.' LIMIT :limit',
            $parameters,
            ['limit' => ParameterType::INTEGER],
        );

        return array_map(static function (array $row): ListedPromotion {
            \assert(\is_string($row['id']) && \is_string($row['name']) && \is_string($row['starts_at']) && \is_string($row['ends_at']));
            \assert(\is_string($row['type']) && \is_string($row['benefit_kind']) && (null === $row['benefit_value'] || \is_int($row['benefit_value'])));
            \assert((null === $row['category_id'] || \is_string($row['category_id'])) && (null === $row['minimum_order_gross'] || \is_int($row['minimum_order_gross'])));
            \assert(\is_int($row['version']) && \is_int($row['variant_count']));
            $utc = new \DateTimeZone('UTC');

            return new ListedPromotion(
                $row['id'],
                $row['name'],
                new PromotionTermsView(
                    $row['type'],
                    $row['benefit_kind'],
                    $row['benefit_value'],
                    $row['category_id'],
                    null,
                    $row['minimum_order_gross'],
                    true === $row['combines_with_catalog'],
                    true === $row['combines_with_cart'],
                    true === $row['combines_with_code'],
                    true === $row['combines_with_free_delivery'],
                ),
                new \DateTimeImmutable($row['starts_at'])->setTimezone($utc),
                new \DateTimeImmutable($row['ends_at'])->setTimezone($utc),
                $row['variant_count'],
                $row['version'],
            );
        }, $rows);
    }

    /**
     * The conditions of the filter at now, the same for a page and for the count, without the cursor.
     *
     * @return array{list<string>, array<string, mixed>} the conditions and the values they bind
     */
    private static function filter(PromotionFilter $filter, \DateTimeImmutable $now): array
    {
        $conditions = [];
        $parameters = [];
        if (null !== $filter->status) {
            $conditions[] = match ($filter->status) {
                PromotionStatus::Planned => 'p.starts_at > CAST(:now AS timestamptz)',
                PromotionStatus::Active => 'p.starts_at <= CAST(:now AS timestamptz) AND p.ends_at > CAST(:now AS timestamptz)',
                PromotionStatus::Ended => 'p.ends_at <= CAST(:now AS timestamptz)',
            };
            $parameters['now'] = $now->format(self::MOMENT);
        }
        if (null !== $filter->type) {
            $conditions[] = 'p.type = :type';
            $parameters['type'] = $filter->type;
        }
        if (null !== $filter->name) {
            $conditions[] = 'p.name ILIKE :name';
            // `%`, `_` and the escape character `\` (PostgreSQL's default) match themselves.
            $parameters['name'] = '%'.strtr($filter->name, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']).'%';
        }

        return [$conditions, $parameters];
    }
}
