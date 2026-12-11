<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Port\SalesRanking;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    description: 'The 10 best products and categories of the current period, by the gross and by the pieces, best first. A category is the current primary category of the product.',
    required: ['productsByGross', 'productsByQuantity', 'categoriesByGross', 'categoriesByQuantity'],
)]
final readonly class SalesRankingResponse
{
    /**
     * @param list<SalesRankingItemResponse> $productsByGross
     * @param list<SalesRankingItemResponse> $productsByQuantity
     * @param list<SalesRankingItemResponse> $categoriesByGross
     * @param list<SalesRankingItemResponse> $categoriesByQuantity
     */
    public function __construct(
        #[OA\Property(type: 'array', maxItems: 10, items: new OA\Items(ref: new Model(type: SalesRankingItemResponse::class)))]
        public array $productsByGross,
        #[OA\Property(type: 'array', maxItems: 10, items: new OA\Items(ref: new Model(type: SalesRankingItemResponse::class)))]
        public array $productsByQuantity,
        #[OA\Property(type: 'array', maxItems: 10, items: new OA\Items(ref: new Model(type: SalesRankingItemResponse::class)))]
        public array $categoriesByGross,
        #[OA\Property(type: 'array', maxItems: 10, items: new OA\Items(ref: new Model(type: SalesRankingItemResponse::class)))]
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
