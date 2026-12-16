<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Application\Port\BackofficeReturnRequestReader;
use App\Ordering\Application\Port\ListedReturnRequest;
use App\Ordering\Application\Query\BackofficeReturnRequestCursor;
use App\Ordering\Application\Query\ReturnRequestSearch;
use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestStatus;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use Doctrine\DBAL\Connection;

/**
 * Reads straight on the connection, one statement per page, without locks. The indexes (status, submitted_at, id) and
 * (submitted_at, id) of ordering_return_request (Version20261211090000) serve the list with and without the status,
 * forwards for the queue of the waiting requests, backwards for the newest first; the kind only filters the rows of the
 * index scan. The cursor is a row comparison in the direction of the sort, so it stays an index condition. The order
 * number comes from the primary key of the order, the pieces from the lines of the request, only for the rows of the page.
 */
final readonly class DbalBackofficeReturnRequestReader implements BackofficeReturnRequestReader
{
    private const string COLUMNS = 'r.id, r.order_id, o.number, r.sequence, r.kind, r.reason, r.status, r.submitted_at, r.decided_at, '
        ."(SELECT COALESCE(SUM((line->>'quantity')::int), 0) FROM jsonb_array_elements(r.lines) AS line) AS pieces, "
        .'o.full_name, o.email, o.currency, jsonb_array_length(r.lines) AS line_count, '
        ."r.lines->0->>'variantId' AS first_variant_id, "
        ."(SELECT l.product_name FROM ordering_order_line l WHERE l.order_id = r.order_id AND l.variant_id = (r.lines->0->>'variantId')::uuid) AS first_product_name, "
        .'ret.refund_amount';
    private const string FROM = 'ordering_return_request r JOIN ordering_order o ON o.id = r.order_id';

    public function __construct(private Connection $connection, private BoundedCounter $counter)
    {
    }

    public function page(?ReturnRequestStatus $status, ?ReturnRequestKind $kind, ?BackofficeReturnRequestCursor $after, int $limit, ?\DateTimeImmutable $submittedUntil = null, ?ReturnRequestSearch $search = null, ?string $customerId = null): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The page limit must be at least 1.');
        }
        $ascending = ReturnRequestStatus::Submitted === $status;
        [$conditions, $parameters] = self::filter($status, $kind, $search, $customerId);
        if (null !== $submittedUntil) {
            $conditions[] = 'r.submitted_at <= :submitted_until';
            $parameters['submitted_until'] = $submittedUntil->format('Y-m-d H:i:s.uP');
        }
        if (null !== $after) {
            if ($after->ascending !== $ascending) {
                throw new \InvalidArgumentException('The cursor is one of another direction.');
            }
            $conditions[] = $ascending ? '(r.submitted_at, r.id) > (:after_at, :after_id)' : '(r.submitted_at, r.id) < (:after_at, :after_id)';
            $parameters['after_at'] = $after->submittedAt->format('Y-m-d H:i:sP');
            $parameters['after_id'] = $after->id;
        }
        $direction = $ascending ? 'ASC' : 'DESC';
        // The return of an accepted request by its unique request id: one row at most.
        $sql = 'SELECT '.self::COLUMNS.' FROM '.self::FROM.' LEFT JOIN ordering_order_return ret ON ret.request_id = r.id'
            .([] === $conditions ? '' : ' WHERE '.implode(' AND ', $conditions))
            ." ORDER BY r.submitted_at {$direction}, r.id {$direction} LIMIT ".$limit;

        return array_map(self::listed(...), $this->connection->fetchAllAssociative($sql, $parameters));
    }

    public function count(?ReturnRequestStatus $status, ?ReturnRequestKind $kind, int $limit = 10_000, ?ReturnRequestSearch $search = null, ?\DateTimeImmutable $submittedBefore = null, ?string $customerId = null): BoundedCount
    {
        [$conditions, $parameters] = self::filter($status, $kind, $search, $customerId);
        if (null !== $submittedBefore) {
            $conditions[] = 'r.submitted_at < :submitted_before';
            $parameters['submitted_before'] = $submittedBefore->format('Y-m-d H:i:s.uP');
        }

        return null === $search && null === $customerId
            ? $this->counter->count('ordering_return_request r', $conditions, $parameters, limit: $limit)
            : $this->counter->count(self::FROM, $conditions, $parameters, limit: $limit);
    }

    /**
     * The search by number goes through the unique number of the order and the index of the requests of an order; the
     * customer through the partial index of the orders of customers and the same index of the requests.
     *
     * @return array{list<string>, array<string, string|int>}
     */
    private static function filter(?ReturnRequestStatus $status, ?ReturnRequestKind $kind, ?ReturnRequestSearch $search, ?string $customerId = null): array
    {
        $conditions = [];
        $parameters = [];
        if (null !== $status) {
            $conditions[] = 'r.status = :status';
            $parameters['status'] = $status->value;
        }
        if (null !== $kind) {
            $conditions[] = 'r.kind = :kind';
            $parameters['kind'] = $kind->value;
        }
        if (null !== $search) {
            $conditions[] = 'o.number = :number';
            $parameters['number'] = $search->orderNumber;
            if (null !== $search->sequence) {
                $conditions[] = 'r.sequence = :sequence';
                $parameters['sequence'] = $search->sequence;
            }
        }

        if (null !== $customerId) {
            $conditions[] = "o.owner_type = 'customer' AND o.customer_id = :customer_id";
            $parameters['customer_id'] = $customerId;
        }

        return [$conditions, $parameters];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function listed(array $row): ListedReturnRequest
    {
        \assert(\is_string($row['id']) && \is_string($row['order_id']) && \is_string($row['number']) && \is_int($row['sequence']));
        \assert(\is_string($row['kind']) && (null === $row['reason'] || \is_string($row['reason'])) && \is_string($row['status']));
        \assert(\is_string($row['submitted_at']) && (null === $row['decided_at'] || \is_string($row['decided_at'])) && \is_int($row['pieces']));
        \assert(\is_string($row['full_name']) && \is_string($row['email']) && \is_string($row['currency']) && \is_int($row['line_count']));
        \assert(\is_string($row['first_variant_id']) && (null === $row['first_product_name'] || \is_string($row['first_product_name'])));
        \assert(null === $row['refund_amount'] || \is_int($row['refund_amount']));

        return new ListedReturnRequest(
            $row['id'], $row['order_id'], $row['number'], $row['sequence'], $row['kind'], $row['reason'], $row['status'],
            new \DateTimeImmutable($row['submitted_at']), $row['pieces'], null === $row['decided_at'] ? null : new \DateTimeImmutable($row['decided_at']),
            $row['full_name'], $row['email'], $row['first_variant_id'], $row['first_product_name'] ?? '', $row['line_count'], $row['refund_amount'], trim($row['currency']),
        );
    }
}
