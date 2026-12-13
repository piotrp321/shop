<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Persistence\Doctrine;

use App\Review\Application\Port\ListedReview;
use App\Review\Application\Port\PublishedReview;
use App\Review\Application\Port\ReviewReader;
use App\Review\Application\Query\BackofficeReviewCursor;
use App\Review\Domain\ReviewStatus;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Reads straight on the connection, one statement per page, without locks. The partial index of the published reviews
 * (product_id, moderated_at, id) serves the store backwards; (status, submitted_at, id) and (submitted_at, id) serve
 * the list of the panel with and without the status, backwards, the cursor a row comparison kept as an index condition;
 * the export reads the primary key backwards.
 */
final readonly class DbalReviewReader implements ReviewReader
{
    private const string LISTED = 'id, product_id, author_name, rating, body, status, submitted_at, version';

    public function __construct(private Connection $connection, private BoundedCounter $counter)
    {
    }

    public function published(string $productId, int $offset, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, author_name, rating, body, moderated_at FROM review_product_review
             WHERE product_id = :productId AND status = 'approved'
             ORDER BY moderated_at DESC, id DESC LIMIT :limit OFFSET :offset",
            ['productId' => $productId, 'limit' => $limit, 'offset' => $offset],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        return array_map(static function (array $row): PublishedReview {
            \assert(\is_string($row['id']) && \is_string($row['author_name']) && \is_int($row['rating']) && (null === $row['body'] || \is_string($row['body'])) && \is_string($row['moderated_at']));

            return new PublishedReview($row['id'], $row['author_name'], $row['rating'], $row['body'], new \DateTimeImmutable($row['moderated_at']));
        }, $rows);
    }

    public function own(string $productId, string $customerId): ?ListedReview
    {
        $row = $this->connection->fetchAssociative(
            'SELECT '.self::LISTED.' FROM review_product_review WHERE product_id = :productId AND customer_id = :customerId',
            ['productId' => $productId, 'customerId' => $customerId],
        );

        return false === $row ? null : self::listed($row);
    }

    public function page(?ReviewStatus $status, ?BackofficeReviewCursor $after, int $limit, ?string $productId = null): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The page limit must be at least 1.');
        }
        [$conditions, $parameters] = self::filter($status, $productId);
        if (null !== $after) {
            $conditions[] = '(submitted_at, id) < (:after_at, :after_id)';
            $parameters['after_at'] = $after->submittedAt->format('Y-m-d H:i:sP');
            $parameters['after_id'] = $after->id;
        }
        $sql = 'SELECT '.self::LISTED.' FROM review_product_review'
            .([] === $conditions ? '' : ' WHERE '.implode(' AND ', $conditions))
            .' ORDER BY submitted_at DESC, id DESC LIMIT '.$limit;

        return array_map(self::listed(...), $this->connection->fetchAllAssociative($sql, $parameters));
    }

    public function exportPage(?ReviewStatus $status, ?string $afterId, \DateTimeImmutable $startedAt, int $limit, ?string $productId = null): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The page limit must be at least 1.');
        }
        [$conditions, $parameters] = self::filter($status, $productId);
        // The moment of a UUIDv7 is the first write of the review (ProductReview::submit, the generator alike).
        $conditions[] = 'uuid_extract_timestamp(id) <= :started_at';
        $parameters['started_at'] = $startedAt->format('Y-m-d H:i:s.uP');
        if (null !== $afterId) {
            $conditions[] = 'id < :after_id';
            $parameters['after_id'] = $afterId;
        }

        return array_map(self::listed(...), $this->connection->fetchAllAssociative(
            'SELECT '.self::LISTED.' FROM review_product_review WHERE '.implode(' AND ', $conditions).' ORDER BY id DESC LIMIT '.$limit,
            $parameters,
        ));
    }

    public function count(?ReviewStatus $status, int $limit = 10_000, ?string $productId = null): BoundedCount
    {
        [$conditions, $parameters] = self::filter($status, $productId);

        return $this->counter->count('review_product_review', $conditions, $parameters, limit: $limit);
    }

    /**
     * @return array{list<string>, array<string, string>}
     */
    private static function filter(?ReviewStatus $status, ?string $productId = null): array
    {
        $conditions = [];
        $parameters = [];
        if (null !== $status) {
            $conditions[] = 'status = :status';
            $parameters['status'] = $status->value;
        }
        if (null !== $productId) {
            // By review_product_review_product_submitted_idx.
            $conditions[] = 'product_id = :product_id';
            $parameters['product_id'] = $productId;
        }

        return [$conditions, $parameters];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function listed(array $row): ListedReview
    {
        \assert(\is_string($row['id']) && \is_string($row['product_id']) && \is_string($row['author_name']) && \is_int($row['rating']));
        \assert((null === $row['body'] || \is_string($row['body'])) && \is_string($row['status']) && \is_string($row['submitted_at']) && \is_int($row['version']));

        return new ListedReview($row['id'], $row['product_id'], $row['author_name'], $row['rating'], $row['body'], $row['status'], new \DateTimeImmutable($row['submitted_at']), $row['version']);
    }
}
