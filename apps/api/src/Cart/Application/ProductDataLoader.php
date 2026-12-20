<?php

declare(strict_types=1);

namespace App\Cart\Application;

use App\Cart\Application\Port\CartPrices;
use App\Cart\Application\Port\ProductCatalog;
use App\Cart\Application\Port\StockAvailability;
use App\Cart\Domain\VariantId;

/**
 * Asks each port once for all the variants; without variants, no port is asked.
 */
final readonly class ProductDataLoader
{
    public function __construct(
        private ProductCatalog $catalog,
        private CartPrices $prices,
        private StockAvailability $stock,
    ) {
    }

    /**
     * @param list<VariantId> $ids
     */
    public function load(array $ids): ProductData
    {
        $distinct = self::distinct($ids);
        if ([] === $distinct) {
            return new ProductData([], [], []);
        }

        return new ProductData($this->catalog->summaries($distinct), $this->prices->current($distinct), $this->stock->of($distinct));
    }

    /**
     * Without the prices, for the read of a cart: its quote gives them (CartViewBuilder::read()).
     *
     * @param list<VariantId> $ids
     */
    public function loadWithoutPrices(array $ids): ProductData
    {
        $distinct = self::distinct($ids);
        if ([] === $distinct) {
            return new ProductData([], [], []);
        }

        return new ProductData($this->catalog->summaries($distinct), [], $this->stock->of($distinct));
    }

    /**
     * @param list<VariantId> $ids
     *
     * @return list<VariantId>
     */
    private static function distinct(array $ids): array
    {
        $distinct = [];
        foreach ($ids as $id) {
            $distinct[$id->toString()] = $id;
        }

        return array_values($distinct);
    }
}
