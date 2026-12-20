<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

final readonly class ImageUploadLimitsResponse
{
    public function __construct(
        public int $maxBytes,
    ) {
    }
}
