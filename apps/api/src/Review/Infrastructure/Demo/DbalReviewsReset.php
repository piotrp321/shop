<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Demo;

use App\Review\Application\Port\ReviewsReset;
use Doctrine\DBAL\Connection;

final readonly class DbalReviewsReset implements ReviewsReset
{
    public function __construct(private Connection $connection)
    {
    }

    public function reset(): void
    {
        $this->connection->executeStatement('TRUNCATE review_product_review, review_product_rating');
    }
}
