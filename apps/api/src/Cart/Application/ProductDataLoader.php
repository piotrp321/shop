<?php

declare(strict_types=1);

namespace App\Cart\Application;

use App\Cart\Application\Port\CartPrices;
use App\Cart\Application\Port\ProductCatalog;
use App\Cart\Application\Port\StockAvailability;
use App\Cart\Domain\ProductNotFound;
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
     * The one step of an addition, for AddCartItemHandler and the first line of CreateGuestCartHandler: the variant
     * as given by the client (a text that is no UUID, or a variant unknown to the catalog, is not found) and the data
     * of the lines present together with it, from one read of every port.
     *
     * @param list<VariantId> $present the variants of the lines the cart has
     *
     * @return array{VariantId, ProductData}
     *
     * @throws ProductNotFound
     */
    public function loadForAddition(string $variantId, array $present): array
    {
        try {
            $variant = VariantId::fromString($variantId);
        } catch (\InvalidArgumentException) {
            throw new ProductNotFound();
        }
        $data = $this->load([...$present, $variant]);
        if (null === $data->summary($variant)) {
            throw new ProductNotFound();
        }

        return [$variant, $data];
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
