<?php

declare(strict_types=1);

namespace App\Review\Domain;

/**
 * The reviews, written in the transaction of the command that changes them. A command locks the review first, so a
 * write of the customer and a decision of staff on one review run one after another.
 */
interface ReviewRepository
{
    /**
     * Stores a new review.
     *
     * @throws ReviewModifiedConcurrently the customer has a review of the product already (written at the same time)
     */
    public function add(ProductReview $review): void;

    /**
     * Stores a review got from one of the locks.
     */
    public function save(ProductReview $review): void;

    /**
     * Locks the review of the customer for the product for the rest of the transaction and reads it under the lock;
     * null when there is none.
     */
    public function lockOf(string $productId, string $customerId): ?ProductReview;

    /**
     * @throws ReviewNotFound also for an id that is no UUID
     */
    public function lock(string $id): ProductReview;
}
