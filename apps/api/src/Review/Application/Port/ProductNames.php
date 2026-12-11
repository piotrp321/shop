<?php

declare(strict_types=1);

namespace App\Review\Application\Port;

/**
 * The current names of products for the list of the panel. The adapter asks Catalog.
 */
interface ProductNames
{
    /**
     * @param list<string> $productIds UUIDs in lower case
     *
     * @return array<string, string> by product id; a product Catalog does not know is missing
     */
    public function of(array $productIds): array;
}
