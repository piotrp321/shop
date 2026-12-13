<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\ProductRatingView;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The published ratings of a product.', required: ['average', 'count'])]
final readonly class BackofficeRatingResponse
{
    public function __construct(
        #[OA\Property(description: 'The average rating with one decimal, rounded half up.', format: 'float', minimum: 1, maximum: 5, example: 4.7)]
        public float $average,
        #[OA\Property(minimum: 1, example: 128)]
        public int $count,
    ) {
    }

    public static function ofNullable(?ProductRatingView $rating): ?self
    {
        return null === $rating ? null : new self($rating->average, $rating->count);
    }
}
