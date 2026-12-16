<?php

declare(strict_types=1);

namespace App\Content\Application\Query;

/**
 * An image of a banner in one size, with the signed addresses of its variants.
 */
final readonly class ImageData
{
    /**
     * @param array<string, list<array{width: int, url: string}>> $variants addresses by output format, widths ascending
     */
    public function __construct(
        public string $alt,
        public string $size,
        public string $aspectRatio,
        public array $variants,
    ) {
    }
}
