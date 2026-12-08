<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Application\Port\DescribedProduct;
use App\Pricing\Application\Port\DirectoryVariant;
use App\Pricing\Domain\Price\VariantPrice;
use App\Pricing\Domain\Price\VariantPriceRepository;
use App\Pricing\Domain\Tax\TaxClassWithoutRate;
use App\Pricing\Domain\Tax\VatRates;

/**
 * The products of Catalog with the stored prices of their variants, read with one query: the rows of the price list and of
 * its export. A variant without a price is listed without one.
 */
final readonly class PriceListItems
{
    public function __construct(
        private VariantPriceRepository $prices,
        private VatRates $rates,
    ) {
    }

    /**
     * @param list<DescribedProduct> $products
     *
     * @return list<PriceListItem>
     *
     * @throws TaxClassWithoutRate when Catalog gives a class that has no rate (the contract test prevents it)
     */
    public function of(array $products): array
    {
        $variantIds = [];
        foreach ($products as $described) {
            foreach ($described->variants as $variant) {
                $variantIds[] = $variant->id;
            }
        }

        $stored = [];
        if ([] !== $variantIds) {
            foreach ($this->prices->findMany($variantIds) as $price) {
                $stored[$price->id()->toString()] = $price;
            }
        }

        return array_map(fn (DescribedProduct $described): PriceListItem => $this->item($described, $stored), $products);
    }

    /**
     * @param array<string, VariantPrice> $stored variant id => price
     */
    private function item(DescribedProduct $described, array $stored): PriceListItem
    {
        $product = $described->product;

        return new PriceListItem(
            $product->id->toString(),
            $product->name,
            $product->taxClass->toString(),
            $this->rates->rateFor($product->taxClass)->basisPoints(),
            array_map(
                function (DirectoryVariant $variant) use ($stored): PriceListVariant {
                    $price = $stored[$variant->id->toString()] ?? null;

                    return new PriceListVariant($variant->id->toString(), $variant->label, null === $price ? null : ListedPrice::of($price, $this->rates), $variant->sku);
                },
                $described->variants,
            ),
        );
    }
}
