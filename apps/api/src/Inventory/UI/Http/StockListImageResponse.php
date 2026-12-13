<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The thumbnail of a product with signed URLs of its variants.', required: ['alt', 'variants'])]
final readonly class StockListImageResponse
{
    /**
     * @param array<string, list<array{width: int, url: string}>> $variants
     */
    public function __construct(
        #[OA\Property(description: 'Alternative text.')]
        public string $alt,
        #[OA\Property(description: 'Signed URLs by output format (the file extension), widths ascending.', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'array', items: new OA\Items(type: 'object', required: ['width', 'url'], properties: [
            new OA\Property(property: 'width', type: 'integer', example: 96),
            new OA\Property(property: 'url', type: 'string', format: 'uri'),
        ])))]
        public array $variants,
    ) {
    }
}
