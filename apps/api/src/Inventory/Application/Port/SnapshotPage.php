<?php

declare(strict_types=1);

namespace App\Inventory\Application\Port;

/**
 * A page of a {@see CatalogSnapshots} snapshot: the products Catalog still has, in the order of the id.
 */
final readonly class SnapshotPage
{
    /**
     * @param list<DescribedProduct> $products
     * @param array<string, mixed>   $cursor   JSON-safe; also on the last page, which holds the snapshot until it is released
     * @param bool                   $ended    the snapshot has no products after this page
     */
    public function __construct(
        public array $products,
        public array $cursor,
        public bool $ended,
    ) {
    }
}
