<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\ProductRatingView;

final readonly class BackofficeRatingResponse
{
    public function __construct(
        public float $average,
        public int $count,
    ) {
    }

    public static function ofNullable(?ProductRatingView $rating): ?self
    {
        return null === $rating ? null : new self($rating->average, $rating->count);
    }
}
