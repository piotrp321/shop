<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Application\Port\BackofficeReturnRequestReader;
use App\Ordering\Application\Port\ListedReturnRequest;
use App\Ordering\Application\Query\BackofficeReturnRequestCursor;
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
        ."(SELECT COALESCE(SUM((line->>'quantity')::int), 0) FROM jsonb_array_elements(r.lines) AS line) AS pieces";

    public function __construct(private Connection $connection, private BoundedCounter $counter)
    {
    }

    public function page(?ReturnRequestStatus $status, ?ReturnRequestKind $kind, ?BackofficeReturnRequestCursor $after, int $limit, ?\DateTimeImmutable $submittedUntil = null): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The page limit must be at least 1.');
        }
        $ascending = ReturnRequestStatus::Submitted === $status;
        [$conditions, $parameters] = self::filter($status, $kind);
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
        $sql = 'SELECT '.self::COLUMNS.' FROM ordering_return_request r JOIN ordering_order o ON o.id = r.order_id'
            .([] === $conditions ? '' : ' WHERE '.implode(' AND ', $conditions))
            ." ORDER BY r.submitted_at {$direction}, r.id {$direction} LIMIT ".$limit;

        return array_map(self::listed(...), $this->connection->fetchAllAssociative($sql, $parameters));
    }

    public function count(?ReturnRequestStatus $status, ?ReturnRequestKind $kind, int $limit = 10_000): BoundedCount
    {
        [$conditions, $parameters] = self::filter($status, $kind);

        return $this->counter->count('ordering_return_request r', $conditions, $parameters, limit: $limit);
    }

    /**
     * @return array{list<string>, array<string, string>}
     */
    private static function filter(?ReturnRequestStatus $status, ?ReturnRequestKind $kind): array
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

        return new ListedReturnRequest($row['id'], $row['order_id'], $row['number'], $row['sequence'], $row['kind'], $row['reason'], $row['status'], new \DateTimeImmutable($row['submitted_at']), $row['pieces'], null === $row['decided_at'] ? null : new \DateTimeImmutable($row['decided_at']));
    }
}
