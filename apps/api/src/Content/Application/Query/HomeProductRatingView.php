<?php

declare(strict_types=1);

namespace App\Content\Application\Query;

final readonly class HomeProductRatingView
{
    public function __construct(public float $average, public int $count)
    {
    }
}
