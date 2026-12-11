<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * The published products of a list of variants, read from the database (not from the search index), in the order of the
 * first variant of each product in the list.
 */
interface PromotedProducts
{
    /**
     * @param list<string> $variantIds variant UUIDs, any case
     * @param positive-int $limit      the most products
     *
     * @return list<PromotedProduct> a product once, a draft and a variant without a product passed over
     *
     * @throws \InvalidArgumentException when an id is not a UUID
     */
    public function of(array $variantIds, int $limit): array;
}
