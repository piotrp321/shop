<?php

declare(strict_types=1);

namespace App\Review\Domain;

/**
 * The published ratings of a product (D6): the number of ratings of each value 1–5. The count, the average and the
 * shares are computed here and nowhere else, so the store only shows them.
 */
final readonly class ProductRating
{
    /**
     * @param array<int, int> $stars the number of ratings by value, keys 1 to 5
     */
    private function __construct(private array $stars)
    {
    }

    /**
     * @param array<int, int> $stars the number of ratings by value 1 to 5; a missing value has none
     *
     * @throws \InvalidArgumentException a value outside 1–5 or a negative number
     */
    public static function of(array $stars): self
    {
        $all = [];
        for ($rating = 1; $rating <= 5; ++$rating) {
            $count = $stars[$rating] ?? 0;
            if ($count < 0) {
                throw new \InvalidArgumentException('A number of ratings is never negative.');
            }
            $all[$rating] = $count;
        }
        if ([] !== array_diff_key($stars, $all)) {
            throw new \InvalidArgumentException('A rating is a value from 1 to 5.');
        }

        return new self($all);
    }

    public static function none(): self
    {
        return self::of([]);
    }

    public function count(): int
    {
        return array_sum($this->stars);
    }

    /**
     * The number of ratings of the value.
     */
    public function stars(int $rating): int
    {
        return $this->stars[$rating] ?? 0;
    }

    /**
     * The average in tenths (47 for 4.7), rounded half up; null without ratings.
     */
    public function averageTenths(): ?int
    {
        $count = $this->count();
        if (0 === $count) {
            return null;
        }
        $sum = 0;
        foreach ($this->stars as $rating => $number) {
            $sum += $rating * $number;
        }

        return intdiv(20 * $sum + $count, 2 * $count);
    }

    /**
     * The average with one decimal, rounded half up; null without ratings.
     */
    public function average(): ?float
    {
        $tenths = $this->averageTenths();

        return null === $tenths ? null : $tenths / 10;
    }

    /**
     * The share of the ratings of the value in whole per cent, rounded half up; 0 without ratings.
     */
    public function percent(int $rating): int
    {
        $count = $this->count();

        return 0 === $count ? 0 : intdiv(200 * $this->stars($rating) + $count, 2 * $count);
    }
}
