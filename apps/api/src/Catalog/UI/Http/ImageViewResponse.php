<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\ImageView;

final readonly class ImageViewResponse
{
    /**
     * @param array<string, list<array{width: int, url: string}>> $variants
     */
    public function __construct(
        public string $alt,
        public string $size,
        public string $aspectRatio,
        public array $variants,
    ) {
    }

    public static function of(ImageView $image): self
    {
        return new self($image->alt, $image->size, $image->aspectRatio, $image->variants);
    }
}
