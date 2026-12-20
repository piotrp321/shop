<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\ProductEditImage;

final readonly class ProductEditImageResponse
{
    public function __construct(
        public string $key,
        public string $alt,
        public ImageViewResponse $preview,
        public ImageViewResponse $large,
    ) {
    }

    public static function of(ProductEditImage $image): self
    {
        return new self($image->key, $image->alt, ImageViewResponse::of($image->preview), ImageViewResponse::of($image->large));
    }
}
