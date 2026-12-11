<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Backoffice;

use App\Backoffice\Application\Port\ReviewQueue;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Persistence\BoundedCounter;

/**
 * The waiting reviews counted up to 1000 through the index of the list of the panel by status.
 */
final readonly class DbalReviewQueue implements ReviewQueue
{
    public const int LIMIT = 1000;

    public function __construct(private BoundedCounter $counter)
    {
    }

    public function pending(): BoundedCount
    {
        return $this->counter->count('review_product_review', ["status = 'pending'"], limit: self::LIMIT);
    }
}
