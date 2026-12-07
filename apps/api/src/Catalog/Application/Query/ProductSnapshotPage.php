<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * A page of the ids of a snapshot of the product index ({@see ReadProductSnapshot}): ascending, possibly of products the
 * database no longer has (deleted after the snapshot was opened), which the reader passes over.
 */
final readonly class ProductSnapshotPage
{
    /**
     * @param list<string>         $productIds
     * @param array<string, mixed> $cursor     JSON-safe: the snapshot and the position after the ids; also on the last page
     * @param bool                 $ended      the snapshot has no ids after this page
     */
    public function __construct(
        public array $productIds,
        public array $cursor,
        public bool $ended,
    ) {
    }
}
