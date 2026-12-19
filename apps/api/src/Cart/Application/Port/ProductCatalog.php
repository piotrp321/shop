<?php

declare(strict_types=1);

namespace App\Cart\Application\Port;

use App\Cart\Domain\ProductId;
use App\Cart\Domain\VariantId;

/**
 * The variants and products Catalog has. A cart keeps no reference to Catalog in its tables.
 */
interface ProductCatalog
{
    /** The most products of one variantsOf(). */
    public const int MAX_PRODUCTS = 100;

    /**
     * One read for all the variants; a variant Catalog does not know is left out.
     *
     * @param list<VariantId> $ids 0 to 100 distinct ids
     *
     * @return list<VariantSummary>
     */
    public function summaries(array $ids): array;

    /**
     * One read for all the products; a product Catalog does not know is left out.
     *
     * @param list<ProductId> $ids           0 to MAX_PRODUCTS distinct ids
     * @param bool            $includeDrafts the variants of drafts too; otherwise a draft is left out
     *
     * @return list<ProductVariants>
     */
    public function variantsOf(array $ids, bool $includeDrafts = false): array;
}
