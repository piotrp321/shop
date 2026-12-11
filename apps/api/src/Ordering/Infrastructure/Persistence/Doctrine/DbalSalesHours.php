<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Application\Port\SalesHours;
use App\Ordering\Application\Port\SalesHoursRebuild;
use App\Ordering\Application\Port\SalesTotals;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderReturnId;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;

/**
 * ordering_sales_hour and ordering_sales_product_day through DBAL, not through records of the ORM (the records only
 * define the schema): an addition is an upsert that joins the transaction of the caller, so concurrent additions to one
 * row wait for each other instead of failing on its key. The values are computed in SQL from the stored order by the
 * expressions of SalesSql, the same the rebuild groups and sums the orders by, so both writes give the same rows.
 *
 * The rebuild of an hour runs in a transaction of its own (READ COMMITTED, the default): it creates the 16 rows of the
 * hour when missing and locks them, and only then counts the orders paid and the refunds completed in the hour, each
 * statement on what has committed by its start. An addition of the hour writes one of these rows in its own transaction
 * before it commits, so it either committed before the lock was granted (the count sees it and the rewrite replaces
 * its addition) or waits for the rebuild to commit and adds itself to the rewritten row; nothing is lost or counted
 * twice. The rows of shards without either are deleted before the commit, so the table holds what the additions alone
 * would have written (an addition waiting for a deleted row inserts it anew).
 *
 * The rows of a day of the products cannot be created ahead (the products are not known), so a payment takes the
 * advisory lock of its day shared before it adds to it, and the rebuild of the day takes it exclusive before it deletes
 * and counts the day: the same two outcomes. The products of an order are written in the order of their id, so two
 * payments of the same products never wait for each other in a cycle.
 */
final readonly class DbalSalesHours implements SalesHours, SalesHoursRebuild
{
    public function __construct(private Connection $connection)
    {
    }

    public function add(OrderId $orderId): void
    {
        $order = ['order' => $orderId->toString()];
        $this->connection->executeStatement(
            \sprintf(
                'INSERT INTO ordering_sales_hour AS s (hour_start, shard, order_count, gross, net, quantity)
                 SELECT %s, %s, 1, %s, %s, %s FROM ordering_order o WHERE o.id = :order AND o.paid_at IS NOT NULL
                 ON CONFLICT (hour_start, shard) DO UPDATE SET order_count = s.order_count + 1, gross = s.gross + EXCLUDED.gross,
                     net = s.net + EXCLUDED.net, quantity = s.quantity + EXCLUDED.quantity',
                SalesSql::hourOf('o.paid_at'),
                SalesSql::shardOf('o.id'),
                SalesSql::goodsGross('o'),
                SalesSql::goodsNet('o'),
                SalesSql::pieces('o'),
            ),
            $order,
        );
        $this->connection->executeQuery(
            \sprintf(
                'SELECT pg_advisory_xact_lock_shared(%d, %s) FROM ordering_order o WHERE o.id = :order AND o.paid_at IS NOT NULL',
                SalesSql::DAY_LOCK_CLASS,
                SalesSql::dayLock(SalesSql::dayOf('o.paid_at')),
            ),
            $order,
        );
        $this->connection->executeStatement(
            \sprintf(
                'INSERT INTO ordering_sales_product_day AS d (day, product_id, quantity, net, gross)
                 SELECT %s, l.product_id, SUM(l.quantity), SUM(l.line_net), SUM(l.line_gross)
                 FROM ordering_order o JOIN ordering_order_line l ON l.order_id = o.id
                 WHERE o.id = :order AND o.paid_at IS NOT NULL
                 GROUP BY 1, 2 ORDER BY 2
                 ON CONFLICT (day, product_id) DO UPDATE SET quantity = d.quantity + EXCLUDED.quantity, net = d.net + EXCLUDED.net, gross = d.gross + EXCLUDED.gross',
                SalesSql::dayOf('o.paid_at'),
            ),
            $order,
        );
    }

    public function addRefund(OrderId $orderId, ?OrderReturnId $returnId): void
    {
        $refund = null === $returnId
            ? \sprintf(
                'SELECT o.id, o.refund_completed_at AS completed_at, %1$s AS gross, %2$s AS net
                 FROM ordering_order o WHERE o.id = :order AND o.refund_completed_at IS NOT NULL',
                SalesSql::cancellationRefundGross('o'),
                SalesSql::refundNet(SalesSql::cancellationRefundGross('o'), 'o'),
            )
            : \sprintf(
                'SELECT o.id, r.refund_completed_at AS completed_at, %1$s AS gross, %2$s AS net
                 FROM ordering_order_return r JOIN ordering_order o ON o.id = r.order_id
                 WHERE r.id = :return AND r.order_id = :order AND r.refund_completed_at IS NOT NULL',
                SalesSql::returnRefundGross('r', 'o'),
                SalesSql::refundNet(SalesSql::returnRefundGross('r', 'o'), 'o'),
            );
        $this->connection->executeStatement(
            \sprintf(
                'INSERT INTO ordering_sales_hour AS s (hour_start, shard, order_count, gross, refund_gross, refund_net)
                 SELECT %s, %s, 0, 0, f.gross, f.net FROM (%s) AS f WHERE f.gross > 0 OR f.net > 0
                 ON CONFLICT (hour_start, shard) DO UPDATE SET refund_gross = s.refund_gross + EXCLUDED.refund_gross, refund_net = s.refund_net + EXCLUDED.refund_net',
                SalesSql::hourOf('f.completed_at'),
                SalesSql::shardOf('f.id'),
                $refund,
            ),
            ['order' => $orderId->toString()] + (null === $returnId ? [] : ['return' => $returnId->toString()]),
        );
    }

    public function totals(\DateTimeImmutable $from, \DateTimeImmutable $to): SalesTotals
    {
        $row = $this->connection->fetchNumeric(
            'SELECT CAST(COALESCE(SUM(order_count), 0) AS bigint), CAST(COALESCE(SUM(gross), 0) AS bigint)
             FROM ordering_sales_hour WHERE hour_start >= :from AND hour_start < :to',
            ['from' => $from, 'to' => $to],
            ['from' => Types::DATETIMETZ_IMMUTABLE, 'to' => Types::DATETIMETZ_IMMUTABLE],
        );
        \assert(\is_array($row) && \is_int($row[0]) && \is_int($row[1]));

        return new SalesTotals($row[0], $row[1]);
    }

    public function nextHour(?\DateTimeImmutable $from): ?\DateTimeImmutable
    {
        // Each side is one step on its index (the partial indexes by paid_at and by refund_completed_at, the primary
        // key); LEAST ignores a NULL.
        $next = $this->connection->fetchOne(
            \sprintf(
                'SELECT LEAST(
                    (SELECT %1$s FROM ordering_order WHERE paid_at >= CAST(:from AS timestamptz) ORDER BY paid_at LIMIT 1),
                    (SELECT %2$s FROM ordering_order WHERE refund_completed_at >= CAST(:from AS timestamptz) ORDER BY refund_completed_at LIMIT 1),
                    (SELECT %2$s FROM ordering_order_return WHERE refund_completed_at >= CAST(:from AS timestamptz) ORDER BY refund_completed_at LIMIT 1),
                    (SELECT hour_start FROM ordering_sales_hour WHERE hour_start >= CAST(:from AS timestamptz) ORDER BY hour_start LIMIT 1)
                 )',
                SalesSql::hourOf('paid_at'),
                SalesSql::hourOf('refund_completed_at'),
            ),
            ['from' => null === $from ? '-infinity' : $from->format('Y-m-d H:i:sP')],
        );
        if (null === $next || false === $next) {
            return null;
        }
        $hour = Type::getType(Types::DATETIMETZ_IMMUTABLE)->convertToPHPValue($next, $this->connection->getDatabasePlatform());
        \assert($hour instanceof \DateTimeImmutable);

        return $hour;
    }

    public function rebuild(\DateTimeImmutable $hour): SalesTotals
    {
        $parameters = ['hour' => $hour, 'next' => $hour->modify('+1 hour')];
        $types = ['hour' => Types::DATETIMETZ_IMMUTABLE, 'next' => Types::DATETIMETZ_IMMUTABLE];

        return $this->connection->transactional(function (Connection $connection) use ($parameters, $types): SalesTotals {
            $connection->executeStatement(
                'INSERT INTO ordering_sales_hour (hour_start, shard, order_count, gross)
                 SELECT :hour, shard, 0, 0 FROM generate_series(0, 15) AS shard
                 ON CONFLICT (hour_start, shard) DO NOTHING',
                $parameters,
                $types,
            );
            $connection->executeQuery('SELECT shard FROM ordering_sales_hour WHERE hour_start = :hour ORDER BY shard FOR UPDATE', $parameters, $types);
            // Counted only now, under the lock: what committed before it is counted, what did not waits for it.
            $connection->executeStatement(
                \sprintf(
                    'UPDATE ordering_sales_hour AS h SET order_count = COALESCE(o.order_count, 0), gross = COALESCE(o.gross, 0),
                         net = COALESCE(o.net, 0), quantity = COALESCE(o.quantity, 0),
                         refund_gross = COALESCE(f.gross, 0), refund_net = COALESCE(f.net, 0)
                     FROM generate_series(0, 15) AS s(shard)
                     LEFT JOIN (
                         SELECT %1$s AS shard, COUNT(*) AS order_count, SUM(%2$s) AS gross, SUM(%3$s) AS net, SUM(%4$s) AS quantity
                         FROM ordering_order o WHERE o.paid_at >= :hour AND o.paid_at < :next GROUP BY 1
                     ) AS o ON o.shard = s.shard
                     LEFT JOIN (
                         SELECT shard, SUM(gross) AS gross, SUM(net) AS net FROM (
                             SELECT %1$s AS shard, %5$s AS gross, %6$s AS net
                             FROM ordering_order o WHERE o.refund_completed_at >= :hour AND o.refund_completed_at < :next
                             UNION ALL
                             SELECT %1$s, %7$s, %8$s
                             FROM ordering_order_return r JOIN ordering_order o ON o.id = r.order_id
                             WHERE r.refund_completed_at >= :hour AND r.refund_completed_at < :next
                         ) AS refunds GROUP BY 1
                     ) AS f ON f.shard = s.shard
                     WHERE h.hour_start = :hour AND h.shard = s.shard',
                    SalesSql::shardOf('o.id'),
                    SalesSql::goodsGross('o'),
                    SalesSql::goodsNet('o'),
                    SalesSql::pieces('o'),
                    SalesSql::cancellationRefundGross('o'),
                    SalesSql::refundNet(SalesSql::cancellationRefundGross('o'), 'o'),
                    SalesSql::returnRefundGross('r', 'o'),
                    SalesSql::refundNet(SalesSql::returnRefundGross('r', 'o'), 'o'),
                ),
                $parameters,
                $types,
            );
            $connection->executeStatement(
                'DELETE FROM ordering_sales_hour WHERE hour_start = :hour AND order_count = 0 AND refund_gross = 0 AND refund_net = 0',
                $parameters,
                $types,
            );

            return $this->totals($parameters['hour'], $parameters['next']);
        });
    }

    public function nextDay(?string $from): ?string
    {
        // The start of the day in the Polish time zone, then one step on each index.
        $next = $this->connection->fetchOne(
            \sprintf(
                'SELECT LEAST(
                    (SELECT %1$s FROM ordering_order WHERE paid_at >= CAST(:from AS timestamp) AT TIME ZONE \'%2$s\' ORDER BY paid_at LIMIT 1),
                    (SELECT day FROM ordering_sales_product_day WHERE day >= CAST(:from AS date) ORDER BY day LIMIT 1)
                 )',
                SalesSql::dayOf('paid_at'),
                SalesSql::TIME_ZONE,
            ),
            ['from' => $from ?? '-infinity'],
        );

        return \is_string($next) ? $next : null;
    }

    public function rebuildDay(string $day): int
    {
        return $this->connection->transactional(static function (Connection $connection) use ($day): int {
            $parameters = ['day' => $day];
            $connection->executeQuery(\sprintf('SELECT pg_advisory_xact_lock(%d, %s)', SalesSql::DAY_LOCK_CLASS, SalesSql::dayLock('CAST(:day AS date)')), $parameters);
            $connection->executeStatement('DELETE FROM ordering_sales_product_day WHERE day = :day', $parameters);

            return (int) $connection->executeStatement(
                \sprintf(
                    'INSERT INTO ordering_sales_product_day (day, product_id, quantity, net, gross)
                     SELECT CAST(:day AS date), l.product_id, SUM(l.quantity), SUM(l.line_net), SUM(l.line_gross)
                     FROM ordering_order o JOIN ordering_order_line l ON l.order_id = o.id
                     WHERE o.paid_at >= CAST(:day AS timestamp) AT TIME ZONE \'%1$s\' AND o.paid_at < (CAST(:day AS timestamp) + interval \'1 day\') AT TIME ZONE \'%1$s\'
                     GROUP BY 2',
                    SalesSql::TIME_ZONE,
                ),
                $parameters,
            );
        });
    }
}
