<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * What a tile of a listing needs of a published product.
 */
final readonly class PromotedProduct
{
    /**
     * @param array{key: string, alt: string}|null $mainImage the first image, null when the product has none
     */
    public function __construct(
        public string $id,
        public int $publicId,
        public string $name,
        public string $shortDescription,
        public ?array $mainImage,
    ) {
    }
}
