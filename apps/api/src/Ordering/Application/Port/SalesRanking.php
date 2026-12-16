<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * The best products and categories of a period, by the gross and by the pieces, each list best first.
 */
final readonly class SalesRanking
{
    /**
     * @param list<SalesRankingItem> $productsByGross
     * @param list<SalesRankingItem> $productsByQuantity
     * @param list<SalesRankingItem> $categoriesByGross
     * @param list<SalesRankingItem> $categoriesByQuantity
     */
    public function __construct(
        public array $productsByGross,
        public array $productsByQuantity,
        public array $categoriesByGross,
        public array $categoriesByQuantity,
    ) {
    }
}
