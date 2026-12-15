<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Application\Port\BackofficeCustomerReader;
use App\Ordering\Application\Port\CustomerSummary;
use App\Ordering\Application\Port\ListedCustomer;
use App\Ordering\Application\Query\BackofficeCustomerCursor;
use App\Ordering\Application\Query\BackofficeCustomerSort;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Reads ordering_customer straight on the connection (the summaries are written by DBAL, see DbalCustomerSummaries),
 * one statement per page, without locks; nothing here writes. Every sort has its index (migration
 * Version20261116090000CreateCustomers): (last_order_at DESC, customer_id), (lower(full_name), customer_id),
 * (order_count DESC, customer_id) and (paid_gross DESC, customer_id); the customer id breaks the ties ascending, so the
 * cursor of a descending sort is `column <= value AND (column < value OR customer_id > id)`, whose first part is an
 * index condition, and the one of the name a row comparison. The fragment is the expressions of the trigram indexes
 * (Version20261116090100IndexCustomerSearch), lower(email) and lower(full_name), each as it is, so the planner joins
 * two bitmap scans; for a fragment from which pg_trgm extracts no trigram the bigram indexes of the same two expressions
 * (Version20261129100200IndexCustomerSearchBigrams, see FragmentRoute) give the candidates the same way. The refunds of a customer are read from its orders on the partial index
 * (customer_id, placed_at DESC, id DESC) of the orders of customers.
 */
final readonly class DbalCustomerReader implements BackofficeCustomerReader
{
    private const string COLUMNS = 'c.customer_id, c.email, c.full_name, c.phone, c.order_count, c.paid_gross, c.first_order_at, c.last_order_at, lower(c.full_name) AS sort_name';
    /** The sorted expression of every sort, by the key of the sort, and the type of the value its cursor holds. */
    private const array SORT_COLUMNS = [
        '-lastOrderAt' => ['c.last_order_at', 'timestamptz'],
        'name' => ['lower(c.full_name)', 'text'],
        '-orderCount' => ['c.order_count', 'int'],
        '-paidGross' => ['c.paid_gross', 'bigint'],
    ];

    public function __construct(private Connection $connection, private BoundedCounter $counter)
    {
    }

    public function page(?string $fragment, BackofficeCustomerSort $sort, ?BackofficeCustomerCursor $after, int $limit): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The page limit must be at least 1.');
        }
        if (null !== $after && $after->sort !== $sort) {
            throw new \InvalidArgumentException('The cursor is of another sort.');
        }
        [$column, $type] = self::SORT_COLUMNS[$sort->value];
        $descending = BackofficeCustomerSort::Name !== $sort;

        [$conditions, $parameters] = self::conditions($fragment);
        $parameters['limit'] = $limit;
        if (null !== $after) {
            $conditions[] = $descending
                ? \sprintf('%1$s <= CAST(:after_value AS %2$s) AND (%1$s < CAST(:after_value AS %2$s) OR c.customer_id > :after_id)', $column, $type)
                : \sprintf('(%s, c.customer_id) > (CAST(:after_value AS %s), :after_id)', $column, $type);
            $parameters['after_value'] = $after->value instanceof \DateTimeImmutable ? $after->value->format('Y-m-d H:i:s.uP') : $after->value;
            $parameters['after_id'] = $after->customerId;
        }

        $sql = 'SELECT '.self::COLUMNS.' FROM ordering_customer c'
            .([] === $conditions ? '' : ' WHERE '.implode(' AND ', $conditions))
            .\sprintf(' ORDER BY %s %s, c.customer_id LIMIT :limit', $column, $descending ? 'DESC' : 'ASC');

        return array_map(self::listed(...), $this->connection->fetchAllAssociative($sql, $parameters, ['limit' => ParameterType::INTEGER]));
    }

    public function exportPage(?string $fragment, ?string $afterCustomerId, \DateTimeImmutable $firstOrderUntil, int $limit): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The page limit must be at least 1.');
        }
        // The primary key gives the order; the bound of the first order and the fragment filter it.
        [$conditions, $parameters] = self::conditions($fragment);
        $conditions[] = 'c.first_order_at <= :first_order_until';
        $parameters['first_order_until'] = $firstOrderUntil->format('Y-m-d H:i:s.uP');
        $parameters['limit'] = $limit;
        if (null !== $afterCustomerId) {
            $conditions[] = 'c.customer_id > :after_id';
            $parameters['after_id'] = $afterCustomerId;
        }

        $sql = 'SELECT '.self::COLUMNS.' FROM ordering_customer c WHERE '.implode(' AND ', $conditions).' ORDER BY c.customer_id LIMIT :limit';

        return array_map(self::listed(...), $this->connection->fetchAllAssociative($sql, $parameters, ['limit' => ParameterType::INTEGER]));
    }

    public function count(?string $fragment, int $limit = BoundedCounter::DEFAULT_LIMIT): BoundedCount
    {
        [$conditions, $parameters] = self::conditions($fragment);

        return $this->counter->count('ordering_customer c', $conditions, $parameters, limit: $limit);
    }

    public function find(string $customerId): ?CustomerSummary
    {
        $row = $this->connection->fetchAssociative(
            'SELECT customer_id, email, full_name, phone, order_count, paid_count, paid_gross, first_order_at, last_order_at FROM ordering_customer WHERE customer_id = ?',
            [$customerId],
        );
        if (false === $row) {
            return null;
        }
        \assert(\is_string($row['customer_id']) && \is_string($row['email']) && \is_string($row['full_name']) && \is_string($row['phone']));
        \assert(\is_int($row['order_count']) && \is_int($row['paid_count']) && \is_int($row['paid_gross']));
        \assert(\is_string($row['first_order_at']) && \is_string($row['last_order_at']));

        return new CustomerSummary(
            $row['customer_id'],
            $row['email'],
            $row['full_name'],
            $row['phone'],
            $row['order_count'],
            $row['paid_count'],
            $row['paid_gross'],
            new \DateTimeImmutable($row['first_order_at']),
            new \DateTimeImmutable($row['last_order_at']),
        );
    }

    public function refundedGross(string $customerId): int
    {
        // The orders of the customer on the partial index of the orders of customers, then their refunds with a
        // completion: the one of the cancellation on the order, those of the returns on the index of their order.
        $refunded = $this->connection->fetchOne(
            "SELECT
                 (SELECT COALESCE(SUM(o.refund_amount), 0) FROM ordering_order o
                  WHERE o.owner_type = 'customer' AND o.customer_id = :customer AND o.refund_completed_at IS NOT NULL)
               + (SELECT COALESCE(SUM(r.refund_amount), 0) FROM ordering_order o JOIN ordering_order_return r ON r.order_id = o.id
                  WHERE o.owner_type = 'customer' AND o.customer_id = :customer AND r.refund_completed_at IS NOT NULL)",
            ['customer' => $customerId],
        );

        \assert(\is_int($refunded) || \is_string($refunded));

        return (int) $refunded;
    }

    /**
     * The condition of the fragment, the same for a page and for the count, without the cursor.
     *
     * @return array{list<string>, array<string, mixed>}
     */
    private static function conditions(?string $fragment): array
    {
        if (null === $fragment) {
            return [[], []];
        }

        // The trigram indexes give the candidates of a fragment with a trigram, the bigram indexes those of one without.
        $route = FragmentRoute::of($fragment);

        return [['('.$route->contains('lower(c.email)').' OR '.$route->contains('lower(c.full_name)').')'], $route->parameters($fragment)];
    }

    /**
     * @param array<string, mixed> $row the columns of self::COLUMNS
     */
    private static function listed(array $row): ListedCustomer
    {
        \assert(\is_string($row['customer_id']) && \is_string($row['email']) && \is_string($row['full_name']) && \is_string($row['phone']) && \is_string($row['sort_name']));
        \assert(\is_int($row['order_count']) && \is_int($row['paid_gross']) && \is_string($row['first_order_at']) && \is_string($row['last_order_at']));

        return new ListedCustomer($row['customer_id'], $row['email'], $row['full_name'], $row['phone'], $row['order_count'], $row['paid_gross'], new \DateTimeImmutable($row['first_order_at']), new \DateTimeImmutable($row['last_order_at']), $row['sort_name']);
    }
}
