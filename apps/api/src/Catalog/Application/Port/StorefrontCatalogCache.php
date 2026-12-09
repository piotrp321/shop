<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * The cache of the store in Varnish for the catalog (docs/features/frontend-cache/spec.md). Pricing and Inventory call
 * it too, after they write a changed price or stock to the index.
 */
interface StorefrontCatalogCache
{
    /**
     * Drops the whole catalog: every read of the API and every page (the tag `catalog`), once.
     *
     * @throws \RuntimeException when Varnish did not take the purge
     */
    public function invalidateCatalog(): void;

    /**
     * The products changed and their documents are in the index: drops their product pages and API reads now and once
     * more after the delay of the second purge (F8); the listings of their categories, of $categoryIdsBefore and of
     * the ancestors of both go to the next window of the grouped purges (F9). A product the database does not have is
     * passed over.
     *
     * @param list<string> $productIds        UUIDs, case-insensitive
     * @param list<string> $categoryIdsBefore the categories of the products before the change (an edit), UUIDs
     *
     * @throws \InvalidArgumentException when an id is not a UUID; nothing is sent
     * @throws \RuntimeException         when Varnish or the Redis of the window did not take the invalidation; the
     *                                   caller's message is retried
     */
    public function invalidateProducts(array $productIds, array $categoryIdsBefore = []): void;
}
