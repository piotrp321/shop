<?php

declare(strict_types=1);

namespace App\Cart\Application\Port;

use App\Cart\Domain\ProductId;
use App\Cart\Domain\VariantId;

/**
 * The authoritative current prices (Pricing). The cart always shows the current price, which is the effective one
 * (the promotional price in an active promotion).
 */
interface CartPrices
{
    /** The most variants of one current(). */
    public const int MAX_PRICED_VARIANTS = 4800;

    /**
     * One read for all the variants; a variant without a current price is left out. With the product of every variant
     * (the caller has it from Catalog), Pricing reads the categories of a promotion by product, without reading the
     * variants; a map that misses a variant is not used.
     *
     * @param list<VariantId>          $ids                  0 to MAX_PRICED_VARIANTS distinct ids (the lines of a
     *                                                       cart, or the variants of a page of the list)
     * @param bool                     $withLowestPriorPrice whether the promotions carry their Omnibus price (only
     *                                                       the offers of the store list show it; it costs two more
     *                                                       reads)
     * @param array<string, ProductId> $products             the product of each variant, by variant id
     *
     * @return list<CartPrice>
     */
    public function current(array $ids, bool $withLowestPriorPrice = false, array $products = []): array;
}
