<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Port\SalesRanking;

final readonly class SalesRankingResponse
{
    /**
     * @param list<SalesRankingItemResponse> $productsByGross
     * @param list<SalesRankingItemResponse> $productsByQuantity
     * @param list<SalesRankingItemResponse> $categoriesByGross
     * @param list<SalesRankingItemResponse> $categoriesByQuantity
     */
    public function __construct(
        public array $productsByGross,
        public array $productsByQuantity,
        public array $categoriesByGross,
        public array $categoriesByQuantity,
    ) {
    }

    public static function of(SalesRanking $ranking): self
    {
        return new self(
            array_map(SalesRankingItemResponse::of(...), $ranking->productsByGross),
            array_map(SalesRankingItemResponse::of(...), $ranking->productsByQuantity),
            array_map(SalesRankingItemResponse::of(...), $ranking->categoriesByGross),
            array_map(SalesRankingItemResponse::of(...), $ranking->categoriesByQuantity),
        );
    }
}
