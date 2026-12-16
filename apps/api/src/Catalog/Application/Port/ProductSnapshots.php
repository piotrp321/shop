<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Query\BackofficeOfferFilter;
use App\Catalog\Application\Query\ProductSnapshotPage;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchIndexOutdated;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Domain\Product\ProductStatus;

/**
 * The ids of the products that match the filters of the panel's lists, read in pages from one snapshot of the search index
 * (a point in time on the alias `products`, drafts too) in the order of the id, for the exports of the panel
 * (docs/features/csv-transfer/spec.md, E5): a product written to the index after the first page is not in the snapshot, and
 * a product the snapshot holds is read once, whatever changes after. The caller releases the snapshot with the cursor of its
 * last page once it is done (also after the last page, so a retried page reads the same snapshot).
 *
 * A snapshot that is gone (expired, or its index deleted by a rebuild) ends the export: the implementation throws the lost
 * snapshot of the exports (Shared), which no retry can fix.
 */
interface ProductSnapshots
{
    /**
     * @param string|null               $term       a part of the name or a product code (normalized)
     * @param string|null               $categoryId the category and its subcategories, main or additional
     * @param array<string, mixed>|null $cursor     the cursor of the previous page, null to open the snapshot
     * @param positive-int              $limit      the most ids of the page
     * @param BackofficeOfferFilter     $offer      the offer filters of the product list (availability, price, brand)
     *
     * @throws \InvalidArgumentException when the cursor is not one of a page
     * @throws SearchUnavailable
     * @throws SearchIndexError
     * @throws SearchIndexOutdated       when the first page finds an index of another definition
     */
    public function read(?string $term, ?string $categoryId, ?ProductStatus $status, bool $withoutImages, ?array $cursor, int $limit, BackofficeOfferFilter $offer = new BackofficeOfferFilter()): ProductSnapshotPage;

    /**
     * Releases the snapshot of the cursor. It never throws: a failure is logged (the snapshot expires on its own).
     *
     * @param array<string, mixed> $cursor
     */
    public function release(array $cursor): void;
}
