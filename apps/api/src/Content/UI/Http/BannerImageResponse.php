<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\ImageData;

final readonly class BannerImageResponse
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

    public static function of(ImageData $image): self
    {
        return new self($image->alt, $image->size, $image->aspectRatio, $image->variants);
    }
}
