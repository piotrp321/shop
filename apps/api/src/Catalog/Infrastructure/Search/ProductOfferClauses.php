<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

/**
 * The conditions on the offer of a product in the index, shared by the listing of the store ({@see ProductSearchQuery})
 * and the product list of the panel ({@see ElasticsearchBackofficeProductSource}), so both mean the same by "buyable",
 * "a price in the range" and "of these brands". Neither adds the status: the store adds `published`, the panel only
 * the status the staff member chose.
 */
final class ProductOfferClauses
{
    /**
     * @param list<string> $brands any of them, compared exactly
     *
     * @return array<string, mixed>
     */
    public static function brands(array $brands): array
    {
        return ['terms' => ['brand' => $brands]];
    }

    /**
     * A variant can be bought now (a price and a unit in stock), or none can.
     *
     * @return array<string, mixed>
     */
    public static function purchasable(bool $purchasable = true): array
    {
        return ['term' => ['purchasable' => $purchasable]];
    }

    /**
     * The gross price of a buyable variant is in the range (grosze, both ends included).
     *
     * @return array<string, mixed>
     */
    public static function buyablePrice(?int $min, ?int $max): array
    {
        $range = [];
        if (null !== $min) {
            $range['gte'] = $min;
        }
        if (null !== $max) {
            $range['lte'] = $max;
        }

        return ['range' => ['buy_prices' => $range]];
    }

    /**
     * By the "from" price, the products without a buyable variant last in either direction.
     *
     * @return array<string, mixed>
     */
    public static function priceSort(bool $descending): array
    {
        return ['from_gross' => ['order' => $descending ? 'desc' : 'asc', 'missing' => '_last']];
    }
}
