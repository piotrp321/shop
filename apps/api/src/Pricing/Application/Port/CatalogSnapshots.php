<?php

declare(strict_types=1);

namespace App\Pricing\Application\Port;

/**
 * The products of Catalog to export with their prices (docs/features/csv-transfer/spec.md, E5): found with the filters of the
 * product list (name, category, status, images, availability, price, brands) in a snapshot of Catalog's search index, in the order of the id, one page at a time, and described (name, tax class,
 * variants; drafts included) from Catalog's tables when the page is read. The caller releases the snapshot with the cursor of
 * its last page once it is done. A snapshot that is gone ends the export with the lost snapshot of the exports (Shared).
 */
interface CatalogSnapshots
{
    /**
     * @param string|null               $term          a literal part of the name or a product code, normalized
     * @param string|null               $categoryId    a category (UUID) with its subcategories, as the main or an additional one
     * @param string|null               $status        'draft' or 'published', null for both
     * @param bool                      $withoutImages only the products without images
     * @param array<string, mixed>|null $cursor        the cursor of the previous page, null to open the snapshot
     * @param positive-int              $limit         the most products of the page
     * @param bool|null                 $purchasable   only the products with (true) or without (false) a variant to buy now
     * @param int|null                  $priceMin      the lowest price in grosze, by the rule of the product list
     * @param int|null                  $priceMax      the highest price in grosze, by the rule of the product list
     * @param list<string>              $brands        any of these brands, none for all
     */
    public function read(?string $term, ?string $categoryId, ?string $status, bool $withoutImages, ?array $cursor, int $limit, ?bool $purchasable = null, ?int $priceMin = null, ?int $priceMax = null, array $brands = []): SnapshotPage;

    /**
     * Never throws: a failure is logged and the snapshot expires on its own.
     *
     * @param array<string, mixed> $cursor
     */
    public function release(array $cursor): void;

    /**
     * @throws CategoryNotFound
     */
    public function categoryName(string $categoryId): string;
}
