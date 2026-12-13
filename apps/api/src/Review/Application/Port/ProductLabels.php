<?php

declare(strict_types=1);

namespace App\Review\Application\Port;

/**
 * The current names and thumbnails of products for the list and the export of the panel. The adapter asks Catalog,
 * all products of a page in one read.
 */
interface ProductLabels
{
    /**
     * @param list<string> $productIds UUIDs in lower case
     *
     * @return array<string, ProductLabel> by product id; a product Catalog does not know is missing
     */
    public function of(array $productIds): array;
}
