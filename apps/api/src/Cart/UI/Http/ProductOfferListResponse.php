<?php

declare(strict_types=1);

namespace App\Cart\UI\Http;

final readonly class ProductOfferListResponse
{
    /**
     * @param list<ProductOfferResponse> $items
     */
    public function __construct(
        public array $items,
    ) {
    }
}
