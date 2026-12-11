<?php

declare(strict_types=1);

namespace App\Review\Domain;

/**
 * A change of the published ratings of a product: one rating of a value added (+1) or taken away (-1).
 */
final readonly class RatingDelta
{
    private function __construct(public int $rating, public int $delta)
    {
    }

    public static function added(int $rating): self
    {
        return new self($rating, 1);
    }

    public static function removed(int $rating): self
    {
        return new self($rating, -1);
    }
}
