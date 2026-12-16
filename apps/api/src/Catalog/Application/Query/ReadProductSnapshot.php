<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * A page of the ids of the products that match the filters of the panel's lists, from a snapshot of the search index in
 * the order of the id ({@see \App\Catalog\Application\Port\ProductSnapshots}), for the exports of the panel. The first
 * page (null cursor) opens the snapshot; {@see ReleaseProductSnapshot} closes it. The filters are the same on every page.
 * The filters are checked by the caller (the export's validation and its check of the category); a category that is gone
 * matches nothing. Answered with a {@see ProductSnapshotPage}.
 */
final readonly class ReadProductSnapshot
{
    /**
     * @param string|null               $term       a part of the name or a product code, normalized
     * @param string|null               $categoryId a category UUID
     * @param string|null               $status     `draft` or `published`
     * @param array<string, mixed>|null $cursor
     * @param positive-int              $limit
     * @param BackofficeOfferFilter     $offer      the offer filters of the product list
     */
    public function __construct(
        public ?string $term,
        public ?string $categoryId,
        public ?string $status,
        public bool $withoutImages,
        public ?array $cursor,
        public int $limit,
        public BackofficeOfferFilter $offer = new BackofficeOfferFilter(),
    ) {
    }
}
