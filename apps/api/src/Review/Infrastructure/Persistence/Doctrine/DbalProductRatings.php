<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Persistence\Doctrine;

use App\Review\Domain\ProductRating;
use App\Review\Domain\ProductRatings;
use App\Review\Domain\RatingDelta;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The published ratings in review_product_rating, changed in the transaction of the review by one atomic statement (an upsert to add, an update to remove), so two
 * reviews of one product moderated at once both count without a lock on the product (an exception to the persistence
 * by records, apps/api/CLAUDE.md).
 */
final readonly class DbalProductRatings implements ProductRatings
{
    public function __construct(private Connection $connection)
    {
    }

    public function apply(string $productId, RatingDelta $delta): void
    {
        $column = 'stars_'.$delta->rating;
        if ($delta->delta > 0) {
            $this->connection->executeStatement(
                "INSERT INTO review_product_rating (product_id, {$column}) VALUES (:productId, 1)
                 ON CONFLICT (product_id) DO UPDATE SET {$column} = review_product_rating.{$column} + 1",
                ['productId' => $productId],
            );

            return;
        }
        // A published rating is always counted: no row, or a count of 0 (the CHECK), breaks that and fails the write.
        $removed = $this->connection->executeStatement(
            "UPDATE review_product_rating SET {$column} = {$column} - 1 WHERE product_id = :productId",
            ['productId' => $productId],
        );
        if (1 !== $removed) {
            throw new \LogicException('No published rating to remove.');
        }
    }

    public function of(array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT product_id, stars_1, stars_2, stars_3, stars_4, stars_5 FROM review_product_rating WHERE product_id IN (:ids)',
            ['ids' => $productIds],
            ['ids' => ArrayParameterType::STRING],
        );
        $ratings = [];
        foreach ($rows as $row) {
            \assert(\is_string($row['product_id']) && \is_int($row['stars_1']) && \is_int($row['stars_2']) && \is_int($row['stars_3']) && \is_int($row['stars_4']) && \is_int($row['stars_5']));
            $rating = ProductRating::of([1 => $row['stars_1'], 2 => $row['stars_2'], 3 => $row['stars_3'], 4 => $row['stars_4'], 5 => $row['stars_5']]);
            if ($rating->count() > 0) {
                $ratings[$row['product_id']] = $rating;
            }
        }

        return $ratings;
    }

    public function total(): ProductRating
    {
        // One row per product with published ratings: 0.1 s per 2 million of them (docs/features/reviews/spec.md, „Panel”).
        $row = $this->connection->fetchAssociative(
            'SELECT COALESCE(SUM(stars_1), 0) AS stars_1, COALESCE(SUM(stars_2), 0) AS stars_2, COALESCE(SUM(stars_3), 0) AS stars_3,
                    COALESCE(SUM(stars_4), 0) AS stars_4, COALESCE(SUM(stars_5), 0) AS stars_5
             FROM review_product_rating',
        );
        \assert(\is_array($row));
        $stars = [];
        for ($rating = 1; $rating <= 5; ++$rating) {
            // SUM of an integer column is a bigint, which PDO gives as an int.
            \assert(\is_int($row['stars_'.$rating]));
            $stars[$rating] = $row['stars_'.$rating];
        }

        return ProductRating::of($stars);
    }
}
