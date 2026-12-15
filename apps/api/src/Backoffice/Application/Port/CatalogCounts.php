<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Port;

use App\Shared\Domain\BoundedCount;

/**
 * What the dashboard needs to know about the catalogue.
 */
final readonly class CatalogCounts
{
    /**
     * @param ?int          $productCount          the estimate of the number of products, null while the database has none
     * @param ?BoundedCount $productsWithoutImages null when it was not asked for
     */
    public function __construct(
        public ?int $productCount,
        public int $categoryCount,
        public ?BoundedCount $productsWithoutImages,
    ) {
    }
}
