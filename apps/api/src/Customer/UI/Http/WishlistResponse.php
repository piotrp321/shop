<?php

declare(strict_types=1);

namespace App\Customer\UI\Http;

final readonly class WishlistResponse
{
    /**
     * @param list<string> $productIds
     */
    public function __construct(
        public array $productIds,
    ) {
    }
}
