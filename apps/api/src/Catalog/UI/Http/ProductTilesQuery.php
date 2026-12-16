<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\GetProductTiles;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The product ids of GET /api/v1/product-tiles, taken from the repeated `productId` key.
 */
final readonly class ProductTilesQuery
{
    /**
     * @param list<string> $productId
     */
    public function __construct(
        #[Assert\Count(min: 1, max: GetProductTiles::MAX_PRODUCTS)]
        #[Assert\All([new Assert\NotBlank(), new Assert\Uuid()])]
        public array $productId = [],
    ) {
    }
}
