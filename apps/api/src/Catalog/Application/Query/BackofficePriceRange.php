<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Search\ProductFacts;

/**
 * The gross prices of the variants of a product that can be bought now, in grosze, by the rule of the search index
 * (the "from" price of the offer and the highest buyable price), so the price of a row agrees with the price filter
 * and sort of the list.
 */
final readonly class BackofficePriceRange
{
    private function __construct(public int $from, public int $to)
    {
    }

    public static function of(?ProductFacts $facts): ?self
    {
        if (null === $facts || null === $facts->fromGross) {
            return null;
        }
        $to = $facts->fromGross;
        foreach ($facts->variants as $variant) {
            if ($variant->purchasable && null !== $variant->gross && $variant->gross > $to) {
                $to = $variant->gross;
            }
        }

        return new self($facts->fromGross, $to);
    }

    /**
     * @param int|null $fromGross the "from" price of the document, null when nothing can be bought
     * @param int|null $maxGross  the highest buyable price of the document
     */
    public static function ofIndex(?int $fromGross, ?int $maxGross): ?self
    {
        return null === $fromGross ? null : new self($fromGross, max($fromGross, $maxGross ?? $fromGross));
    }
}
