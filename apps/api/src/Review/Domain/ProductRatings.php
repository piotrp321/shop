<?php

declare(strict_types=1);

namespace App\Review\Domain;

/**
 * The published ratings of the products (D6), changed in the transaction of the review whose publication changed.
 */
interface ProductRatings
{
    /**
     * Adds the change atomically, so changes of two reviews of one product at once are both kept.
     */
    public function apply(string $productId, RatingDelta $delta): void;

    /**
     * @param list<string> $productIds UUIDs in lower case
     *
     * @return array<string, ProductRating> by product id; a product without published ratings is missing
     */
    public function of(array $productIds): array;

    /**
     * The published ratings of all products together (the summary of the panel): one sum over the ratings of the
     * products, not over the reviews.
     */
    public function total(): ProductRating;
}
