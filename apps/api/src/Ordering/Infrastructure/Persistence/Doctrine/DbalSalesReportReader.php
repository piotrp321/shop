<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Application\Port\SalesFigures;
use App\Ordering\Application\Port\SalesRanking;
use App\Ordering\Application\Port\SalesRankingItem;
use App\Ordering\Application\Port\SalesReportReader;
use App\Ordering\Application\Query\SalesReportGranularity;
use App\Ordering\Application\Query\SalesReportRange;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * The sales report from ordering_sales_hour (the buckets: at most 16 rows per hour of the range) and
 * ordering_sales_product_day (the ranking: the rows of the days of the range, summed per product once, then ordered by
 * the gross and by the pieces, and per category).
 *
 * The ranking reads the current name of the product and its current primary category from catalog_product and
 * catalog_category: an explicit exception from the boundaries of the modules (apps/api/CLAUDE.md), because the category
 * is the current one (D4) and the ranking of the categories sums every product sold in the period, which no port of
 * Catalog could take.
 */
final readonly class DbalSalesReportReader implements SalesReportReader
{
    public function __construct(private Connection $connection)
    {
    }

    public function buckets(SalesReportRange $range): array
    {
        $local = \sprintf("(hour_start AT TIME ZONE '%s')", SalesSql::TIME_ZONE);
        $day = \sprintf('(CAST(%s AS date) - CAST(:first_day AS date))', $local);
        $bucket = match ($range->granularity) {
            SalesReportGranularity::Hour => 'CAST(EXTRACT(EPOCH FROM hour_start - :start) / 3600 AS int)',
            SalesReportGranularity::Day => $day,
            SalesReportGranularity::Week => $day.' / 7',
            SalesReportGranularity::Month => \sprintf('CAST(EXTRACT(YEAR FROM %1$s) * 12 + EXTRACT(MONTH FROM %1$s) - 1 AS int) - :first_month', $local),
        };
        $rows = $this->connection->fetchAllNumeric(
            \sprintf(
                'SELECT %s AS bucket, CAST(SUM(order_count) AS bigint), CAST(SUM(quantity) AS bigint), CAST(SUM(net) AS bigint),
                        CAST(SUM(gross) AS bigint), CAST(SUM(refund_net) AS bigint), CAST(SUM(refund_gross) AS bigint)
                 FROM ordering_sales_hour WHERE hour_start >= :start AND hour_start < :end GROUP BY 1',
                $bucket,
            ),
            ['start' => $range->start, 'end' => $range->end, 'first_day' => $range->firstDay(), 'first_month' => $range->firstMonthIndex()],
            ['start' => Types::DATETIMETZ_IMMUTABLE, 'end' => Types::DATETIMETZ_IMMUTABLE, 'first_month' => Types::INTEGER],
        );
        $buckets = [];
        foreach ($rows as $row) {
            $values = array_map(static fn (mixed $value): int => \is_int($value) ? $value : throw new \UnexpectedValueException('A sum of the sales is no integer.'), $row);
            $buckets[$values[0]] = new SalesFigures($values[1], $values[2], $values[3], $values[4], $values[5], $values[6]);
        }

        return $buckets;
    }

    public function ranking(SalesReportRange $range, int $limit): SalesRanking
    {
        // One pass over the rows of the days: the products are summed once (MATERIALIZED) and read four times.
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                WITH product AS MATERIALIZED (
                    SELECT product_id, SUM(quantity) AS quantity, SUM(net) AS net, SUM(gross) AS gross
                    FROM ordering_sales_product_day WHERE day >= CAST(:first_day AS date) AND day <= CAST(:last_day AS date)
                    GROUP BY product_id
                ), category AS MATERIALIZED (
                    SELECT p.primary_category_id AS id, SUM(t.quantity) AS quantity, SUM(t.net) AS net, SUM(t.gross) AS gross
                    FROM product t JOIN catalog_product p ON p.id = t.product_id
                    GROUP BY p.primary_category_id
                )
                SELECT 'product_gross' AS list, r.* FROM (
                    SELECT CAST(t.product_id AS text) AS id, p.name, t.quantity, t.net, t.gross FROM (SELECT * FROM product ORDER BY gross DESC, quantity DESC, product_id LIMIT :limit) t
                    LEFT JOIN catalog_product p ON p.id = t.product_id ORDER BY t.gross DESC, t.quantity DESC, t.product_id
                ) r
                UNION ALL
                SELECT 'product_quantity', r.* FROM (
                    SELECT CAST(t.product_id AS text), p.name, t.quantity, t.net, t.gross FROM (SELECT * FROM product ORDER BY quantity DESC, gross DESC, product_id LIMIT :limit) t
                    LEFT JOIN catalog_product p ON p.id = t.product_id ORDER BY t.quantity DESC, t.gross DESC, t.product_id
                ) r
                UNION ALL
                SELECT 'category_gross', r.* FROM (
                    SELECT CAST(t.id AS text), c.name, t.quantity, t.net, t.gross FROM (SELECT * FROM category ORDER BY gross DESC, quantity DESC, id LIMIT :limit) t
                    LEFT JOIN catalog_category c ON c.id = t.id ORDER BY t.gross DESC, t.quantity DESC, t.id
                ) r
                UNION ALL
                SELECT 'category_quantity', r.* FROM (
                    SELECT CAST(t.id AS text), c.name, t.quantity, t.net, t.gross FROM (SELECT * FROM category ORDER BY quantity DESC, gross DESC, id LIMIT :limit) t
                    LEFT JOIN catalog_category c ON c.id = t.id ORDER BY t.quantity DESC, t.gross DESC, t.id
                ) r
                SQL,
            ['first_day' => $range->firstDay(), 'last_day' => $range->lastDay(), 'limit' => $limit],
            ['limit' => Types::INTEGER],
        );
        $lists = ['product_gross' => [], 'product_quantity' => [], 'category_gross' => [], 'category_quantity' => []];
        foreach ($rows as $row) {
            \assert(\is_string($row['list']) && \is_string($row['id']) && (null === $row['name'] || \is_string($row['name'])));
            $lists[$row['list']][] = new SalesRankingItem($row['id'], $row['name'], self::int($row['quantity']), self::int($row['net']), self::int($row['gross']));
        }

        return new SalesRanking($lists['product_gross'], $lists['product_quantity'], $lists['category_gross'], $lists['category_quantity']);
    }

    /**
     * A sum of bigints is a numeric, which the driver gives as a string.
     */
    private static function int(mixed $value): int
    {
        if (\is_int($value)) {
            return $value;
        }
        if (\is_string($value) && 1 === preg_match('/^-?\d+$/D', $value)) {
            return (int) $value;
        }

        throw new \UnexpectedValueException('A sum of the sales is no integer.');
    }
}
