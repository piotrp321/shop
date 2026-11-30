<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The limits of an image upload the panel checks before sending a file.', required: ['maxBytes'])]
final readonly class ImageUploadLimitsResponse
{
    public function __construct(
        #[OA\Property(description: 'Largest accepted file in bytes; a larger file is refused with a 422 and, above the limit of the proxies, never reaches the API.', example: 67108864)]
        public int $maxBytes,
    ) {
    }
}
