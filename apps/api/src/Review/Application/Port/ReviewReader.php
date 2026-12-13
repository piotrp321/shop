<?php

declare(strict_types=1);

namespace App\Review\Application\Port;

use App\Review\Application\Query\BackofficeReviewCursor;
use App\Review\Domain\ReviewStatus;
use App\Shared\Domain\BoundedCount;

/**
 * The reads of the reviews, straight from the database, without locks.
 */
interface ReviewReader
{
    /**
     * The published reviews of the product, the latest published first.
     *
     * @return list<PublishedReview>
     */
    public function published(string $productId, int $offset, int $limit): array;

    /**
     * The review of the customer for the product.
     */
    public function own(string $productId, string $customerId): ?ListedReview;

    /**
     * A page of the list of the panel, the latest written by the customer first; with $productId only the reviews of
     * that product.
     *
     * @return list<ListedReview>
     */
    public function page(?ReviewStatus $status, ?BackofficeReviewCursor $after, int $limit, ?string $productId = null): array;

    /**
     * A page of the export of the list: by id descending (the id is set at the first write and never changes), after the
     * id of the previous page, only the reviews first written at or before the start of the job; with a product, only
     * the reviews of that product.
     *
     * @return list<ListedReview>
     */
    public function exportPage(?ReviewStatus $status, ?string $afterId, \DateTimeImmutable $startedAt, int $limit, ?string $productId = null): array;

    public function count(?ReviewStatus $status, int $limit = 10_000, ?string $productId = null): BoundedCount;
}
