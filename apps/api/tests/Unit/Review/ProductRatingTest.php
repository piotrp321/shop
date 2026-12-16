<?php

declare(strict_types=1);

namespace App\Tests\Unit\Review;

use App\Review\Domain\ProductRating;
use PHPUnit\Framework\TestCase;

/**
 * The published ratings of a product: the average with one decimal and the shares, rounded half up in integers.
 */
final class ProductRatingTest extends TestCase
{
    public function testTheAverageAndTheSharesAreRoundedHalfUp(): void
    {
        // 2 × 5 + 1 × 4 = 14 / 3 = 4.666…: 4.7; shares 66.6…% and 33.3…%: 67 and 33.
        $rating = ProductRating::of([5 => 2, 4 => 1]);

        self::assertSame([3, 47, 4.7], [$rating->count(), $rating->averageTenths(), $rating->average()]);
        self::assertSame([67, 33, 0], [$rating->percent(5), $rating->percent(4), $rating->percent(1)]);
        // 4.25 and 4.75 round up; 12.5% rounds up.
        self::assertSame(43, ProductRating::of([5 => 1, 4 => 3])->averageTenths());
        self::assertSame(48, ProductRating::of([5 => 3, 4 => 1])->averageTenths());
        self::assertSame(13, ProductRating::of([5 => 7, 1 => 1])->percent(1));
    }

    public function testNoRatingHasNoAverage(): void
    {
        $none = ProductRating::none();

        self::assertSame([0, null, null, 0], [$none->count(), $none->averageTenths(), $none->average(), $none->percent(5)]);
    }

    public function testACountIsNeverNegativeAndARatingIsOneToFive(): void
    {
        foreach ([[1 => -1], [6 => 1], [0 => 1]] as $stars) {
            try {
                ProductRating::of($stars);
                self::fail('Accepted '.json_encode($stars));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
