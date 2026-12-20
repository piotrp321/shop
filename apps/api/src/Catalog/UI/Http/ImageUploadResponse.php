<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Command\StoredProductImage;

final readonly class ImageUploadResponse
{
    public function __construct(
        public string $key,
        public ImagePreviewResponse $preview,
    ) {
    }

    public static function of(StoredProductImage $image): self
    {
        return new self($image->key, ImagePreviewResponse::of($image->preview));
    }
}
