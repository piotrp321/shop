<?php

declare(strict_types=1);

namespace App\Review\Application\View;

use App\Review\Domain\ProductRating;

/**
 * The published ratings of a product (the store) or of the whole shop (the panel): the count, the average with one
 * decimal (null without ratings) and the number and share of each rating, 5 to 1.
 */
final readonly class RatingSummaryView
{
    /**
     * @param list<array{rating: int, count: int, percent: int}> $stars
     */
    public function __construct(public ?float $average, public int $count, public array $stars)
    {
    }

    public static function of(ProductRating $rating): self
    {
        $stars = [];
        for ($value = 5; $value >= 1; --$value) {
            $stars[] = ['rating' => $value, 'count' => $rating->stars($value), 'percent' => $rating->percent($value)];
        }

        return new self($rating->average(), $rating->count(), $stars);
    }
}
