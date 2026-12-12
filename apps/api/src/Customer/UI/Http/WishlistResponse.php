<?php

declare(strict_types=1);

namespace App\Customer\UI\Http;

use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The favourite products of the customer, the newest first; at most 500.', required: ['productIds'])]
final readonly class WishlistResponse
{
    /**
     * @param list<string> $productIds
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string', format: 'uuid'), maxItems: 500)]
        public array $productIds,
    ) {
    }
}
