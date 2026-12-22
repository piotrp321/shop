<?php

declare(strict_types=1);

namespace App\Cart\Application\Query;

/**
 * The offers of 1 to MAX_BATCH_PRODUCTS products (a page of the product list of the store, at most MAX_PRODUCTS, or a
 * batch of the search index): their variants with prices, promotions and levels, the "from" price, its promotion and
 * the level of each product, computed from its purchasable variants. With `withLowestPriorPrice` the promotions carry
 * their Omnibus price (the offers of the store); the search index does not need it.
 */
final readonly class GetProductOffers
{
    /** A page of the product list of the store: the most products the endpoint accepts. */
    public const int MAX_PRODUCTS = 48;

    /**
     * The most products of one query: a batch of the search index is read at once, and the handler splits the reads
     * by the limits of Catalog, Pricing and Inventory, so the number of reads follows the number of variants.
     */
    public const int MAX_BATCH_PRODUCTS = 1000;

    /**
     * @param list<string> $productIds product UUIDs
     */
    public function __construct(
        public array $productIds,
        public bool $withLowestPriorPrice,
        /** Also the offers of drafts: the search index and the product list of the panel, never the store. */
        public bool $includeDrafts = false,
    ) {
    }
}
