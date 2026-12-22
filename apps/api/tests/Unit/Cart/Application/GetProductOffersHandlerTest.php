<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cart\Application;

use App\Cart\Application\Port\CartPrices;
use App\Cart\Application\Port\ProductCatalog;
use App\Cart\Application\Port\StockAvailability;
use App\Cart\Application\Query\GetProductOffers;
use App\Cart\Application\Query\GetProductOffersHandler;
use App\Cart\Application\Query\InvalidProductOffersQuery;
use App\Cart\Application\View\FromPromotionView;
use App\Cart\Application\View\ProductOfferView;
use App\Cart\Application\View\VariantOfferView;
use App\Cart\Application\View\VariantPromotionView;
use App\Tests\Unit\Cart\InMemoryProducts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The offers of the products of a page of the list: the variants from Catalog, their prices from Pricing and their
 * stock from Inventory, one call of each port for all the products of a page and as few as the limits of the ports
 * allow for a batch of the search index; the "from" price and the level of a product come from its purchasable
 * variants only.
 */
final class GetProductOffersHandlerTest extends TestCase
{
    private const string SHOES = 'c0ffee00-0000-4000-8000-000000000001';
    private const string SHOES_42 = '0192f0c4-7c1a-7c4e-9a6e-000000000042';
    private const string SHOES_43 = '0192f0c4-7c1a-7c4e-9a6e-000000000043';
    private const string SHOES_44 = '0192f0c4-7c1a-7c4e-9a6e-000000000044';
    private const string SHOES_45 = '0192f0c4-7c1a-7c4e-9a6e-000000000045';
    private const string DUMBBELLS = 'c0ffee00-0000-4000-8000-000000000002';
    private const string DUMBBELLS_DEFAULT = '0192f0c4-7c1a-7c4e-9a6e-0000000000d0';
    private const string KAYAK = 'c0ffee00-0000-4000-8000-000000000003';
    private const string KAYAK_GREEN = '0192f0c4-7c1a-7c4e-9a6e-0000000000a1';
    private const string KAYAK_RED = '0192f0c4-7c1a-7c4e-9a6e-0000000000a2';
    private const string UNKNOWN = 'c0ffee00-0000-4000-8000-0000000000ff';

    private InMemoryProducts $products;

    protected function setUp(): void
    {
        $this->products = new InMemoryProducts()
            ->axes(self::SHOES, ['Kolor', 'Rozmiar'])
            ->variant(self::SHOES_42, 'Buty Asfalt', 30_000, 20, self::SHOES, 'czarne, 42')
            // No current price (none, or at an outdated VAT rate: Pricing gives none for it).
            ->variant(self::SHOES_43, 'Buty Asfalt', null, 20, self::SHOES, 'czarne, 43')
            ->variant(self::SHOES_44, 'Buty Asfalt', 25_000, 0, self::SHOES, 'czarne, 44')
            ->variant(self::SHOES_45, 'Buty Asfalt', 32_000, 3, self::SHOES, 'czarne, 45')
            ->variant(self::DUMBBELLS_DEFAULT, 'Hantle', 19_900, 4, self::DUMBBELLS)
            ->axes(self::KAYAK, ['Kolor'])
            ->variant(self::KAYAK_GREEN, 'Kajak', 150_000, 0, self::KAYAK, 'zielony')
            ->variant(self::KAYAK_RED, 'Kajak', null, 10, self::KAYAK, 'czerwony');
    }

    public function testTheOfferOfAProductComesFromItsPurchasableVariants(): void
    {
        [$shoes] = $this->offers([self::SHOES]);

        self::assertSame(self::SHOES, $shoes->productId);
        self::assertSame(['Kolor', 'Rozmiar'], $shoes->variantAxes);
        self::assertSame(30_000, $shoes->fromGross, 'the cheaper 44 has no unit, so it is left out');
        self::assertTrue($shoes->hasPriceRange);
        self::assertSame('PLN', $shoes->currency);
        self::assertSame('in_stock', $shoes->level);
        self::assertSame(
            [
                [self::SHOES_42, 'czarne, 42', 30_000, 'in_stock', true],
                [self::SHOES_43, 'czarne, 43', null, 'in_stock', false],
                [self::SHOES_44, 'czarne, 44', 25_000, 'out_of_stock', false],
                [self::SHOES_45, 'czarne, 45', 32_000, 'low_stock', true],
            ],
            array_map(static fn (VariantOfferView $v): array => [$v->variantId, $v->label, $v->gross, $v->level, $v->purchasable], $shoes->variants),
        );
    }

    public function testAPromotedVariantHasItsEffectivePriceTheCatalogPriceAndItsPromotion(): void
    {
        // 45 is the cheapest purchasable variant in a promotion; 42 is promoted too.
        $this->products
            ->variant(self::SHOES_45, 'Buty Asfalt', 24_000, 3, self::SHOES, 'czarne, 45')
            ->promoted(self::SHOES_45, 32_000, '2026-11-20T00:00:00Z', 29_000)
            ->promoted(self::SHOES_42, 37_500, '2026-11-21T00:00:00Z', null);

        [$shoes] = $this->offers([self::SHOES], withLowestPriorPrice: true);

        self::assertSame(24_000, $shoes->fromGross);
        self::assertEquals(new FromPromotionView(29_000), $shoes->fromPromotion);
        self::assertEquals(
            [
                [self::SHOES_42, 30_000, 37_500, new VariantPromotionView(new \DateTimeImmutable('2026-11-21T00:00:00Z'), null)],
                [self::SHOES_43, null, null, null],
                [self::SHOES_44, 25_000, 25_000, null],
                [self::SHOES_45, 24_000, 32_000, new VariantPromotionView(new \DateTimeImmutable('2026-11-20T00:00:00Z'), 29_000)],
            ],
            array_map(static fn (VariantOfferView $v): array => [$v->variantId, $v->gross, $v->regularGross, $v->promotion], $shoes->variants),
        );
        self::assertSame([true], $this->products->lowestPriorPriceFlags);
    }

    public function testTheFromPromotionIsNullWhenTheVariantOfTheFromPriceIsNotPromoted(): void
    {
        $this->products->promoted(self::SHOES_45, 40_000, '2026-11-20T00:00:00Z', 35_000);

        [$shoes] = $this->offers([self::SHOES], withLowestPriorPrice: true);

        self::assertSame(30_000, $shoes->fromGross);
        self::assertNull($shoes->fromPromotion);
    }

    public function testWithoutTheFlagPricingIsNotAskedForTheOmnibusPrice(): void
    {
        $this->offers([self::SHOES]);

        self::assertSame([false], $this->products->lowestPriorPriceFlags);
    }

    public function testAProductWithTheDefaultVariantHasItsPriceWithoutARange(): void
    {
        [$dumbbells] = $this->offers([self::DUMBBELLS]);

        self::assertSame([], $dumbbells->variantAxes);
        self::assertSame(19_900, $dumbbells->fromGross);
        self::assertFalse($dumbbells->hasPriceRange);
        self::assertSame('low_stock', $dumbbells->level);
        self::assertSame([[self::DUMBBELLS_DEFAULT, '', 19_900, 'low_stock', true]], array_map(static fn (VariantOfferView $v): array => [$v->variantId, $v->label, $v->gross, $v->level, $v->purchasable], $dumbbells->variants));
    }

    public function testAProductWithoutAPurchasableVariantHasNoPriceAndIsOutOfStock(): void
    {
        [$kayak] = $this->offers([self::KAYAK]);

        self::assertNull($kayak->fromGross);
        self::assertFalse($kayak->hasPriceRange);
        self::assertSame('out_of_stock', $kayak->level);
        self::assertSame([[self::KAYAK_GREEN, 150_000, false], [self::KAYAK_RED, null, false]], array_map(static fn (VariantOfferView $v): array => [$v->variantId, $v->gross, $v->purchasable], $kayak->variants));
    }

    public function testEveryRequestedProductHasOneOfferInTheOrderOfTheRequest(): void
    {
        $offers = $this->offers([self::KAYAK, self::UNKNOWN, strtoupper(self::SHOES), self::KAYAK, self::DUMBBELLS]);

        self::assertSame([self::KAYAK, self::UNKNOWN, self::SHOES, self::DUMBBELLS], array_map(static fn (ProductOfferView $o): string => $o->productId, $offers));
        $unknown = $offers[1];
        self::assertSame([], $unknown->variantAxes, 'a product unknown to Catalog has no variants');
        self::assertSame([], $unknown->variants);
        self::assertNull($unknown->fromGross);
        self::assertFalse($unknown->hasPriceRange);
        self::assertSame('PLN', $unknown->currency);
        self::assertSame('out_of_stock', $unknown->level);
        self::assertNull($unknown->fromPromotion);
    }

    public function testEveryPortIsAskedOnceForAllTheVariantsOfAllTheProducts(): void
    {
        $this->offers([self::SHOES, self::DUMBBELLS, self::UNKNOWN, self::KAYAK]);

        self::assertSame([[self::SHOES, self::DUMBBELLS, self::UNKNOWN, self::KAYAK]], $this->products->variantsOfCalls());
        $variants = [self::SHOES_42, self::SHOES_43, self::SHOES_44, self::SHOES_45, self::DUMBBELLS_DEFAULT, self::KAYAK_GREEN, self::KAYAK_RED];
        self::assertSame(['summaries' => [], 'current' => [$variants], 'of' => [$variants]], $this->products->calls());
        self::assertSame([[
            self::SHOES_42 => self::SHOES, self::SHOES_43 => self::SHOES, self::SHOES_44 => self::SHOES, self::SHOES_45 => self::SHOES,
            self::DUMBBELLS_DEFAULT => self::DUMBBELLS, self::KAYAK_GREEN => self::KAYAK, self::KAYAK_RED => self::KAYAK,
        ]], $this->products->productMaps, 'Pricing gets the product of every variant from Catalog');
    }

    public function testWithoutVariantsNeitherPricesNorStockAreAsked(): void
    {
        $offers = $this->offers([self::UNKNOWN]);

        self::assertCount(1, $offers);
        self::assertSame(['summaries' => [], 'current' => [], 'of' => []], $this->products->calls());
    }

    public function testTheOffersNeverCarryTheAvailableUnits(): void
    {
        $this->products->variant(self::DUMBBELLS_DEFAULT, 'Hantle', 19_900, 7357, self::DUMBBELLS);

        self::assertStringNotContainsString('7357', json_encode($this->offers([self::DUMBBELLS]), \JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'no id' => [[]];
        yield 'one id over the limit' => [self::productIds(GetProductOffers::MAX_BATCH_PRODUCTS + 1)];
        yield 'not a uuid' => [[self::SHOES, 'abc']];
    }

    /**
     * @param list<string> $productIds
     */
    #[DataProvider('invalidQueries')]
    public function testAnInvalidQueryAsksNoPort(array $productIds): void
    {
        try {
            $this->offers($productIds);
            self::fail('Expected InvalidProductOffersQuery.');
        } catch (InvalidProductOffersQuery) {
        }
        self::assertSame([], $this->products->variantsOfCalls());
    }

    public function testTheLimitIsAllowed(): void
    {
        self::assertCount(GetProductOffers::MAX_BATCH_PRODUCTS, $this->offers(self::productIds(GetProductOffers::MAX_BATCH_PRODUCTS)));
    }

    public function testABatchIsReadInCallsWithinTheLimitsOfThePorts(): void
    {
        // 101 products, 50 variants each: two calls to Catalog (100 + 1 products), two to Pricing and Inventory
        // (4800 + 250 variants), every offer in the order of the request.
        $products = new InMemoryProducts();
        $productIds = self::productIds(ProductCatalog::MAX_PRODUCTS + 1);
        foreach ($productIds as $p => $productId) {
            for ($v = 0; $v < 50; ++$v) {
                $products->variant(\sprintf('0192f0c4-7c1a-7c4e-9a6e-%06d%06d', $p, $v), productId: $productId);
            }
        }

        $offers = new GetProductOffersHandler($products, $products, $products)(new GetProductOffers($productIds, false));

        self::assertSame($productIds, array_map(static fn (ProductOfferView $offer): string => $offer->productId, $offers));
        self::assertSame([1000, 1000], [$offers[0]->fromGross, $offers[100]->fromGross]);
        self::assertSame([ProductCatalog::MAX_PRODUCTS, 1], array_map(\count(...), $products->variantsOfCalls()));
        self::assertSame([CartPrices::MAX_PRICED_VARIANTS, 250], array_map(\count(...), $products->calls()['current']));
        self::assertSame([StockAvailability::MAX_STOCKED_VARIANTS, 250], array_map(\count(...), $products->calls()['of']));
    }

    public function testAProductIsNeverSplitBetweenTwoCallsToPricingAndInventory(): void
    {
        // 69 products, 70 variants each: 68 of them (4760 variants) fill the first call, the 69th would cross 4800,
        // so it goes whole to the second one, together with its stock.
        $products = new InMemoryProducts();
        $productIds = self::productIds(69);
        $variantsOf = [];
        foreach ($productIds as $p => $productId) {
            for ($v = 0; $v < 70; ++$v) {
                $variantId = \sprintf('0192f0c4-7c1a-7c4e-9a6e-%06d%06d', $p, $v);
                $products->variant($variantId, productId: $productId);
                $variantsOf[$variantId] = $productId;
            }
        }

        new GetProductOffersHandler($products, $products, $products)(new GetProductOffers($productIds, false));

        foreach (['current', 'of'] as $port) {
            $calls = $products->calls()[$port];
            self::assertSame([68 * 70, 70], array_map(\count(...), $calls), $port);
            $productsPerCall = array_map(static fn (array $call): array => array_values(array_unique(array_map(static fn (string $id): string => $variantsOf[$id], $call))), $calls);
            self::assertSame([], array_values(array_intersect(...$productsPerCall)), $port.': a product in two calls');
        }
        foreach ($products->calls()['current'] as $n => $call) {
            self::assertSame(array_intersect_key($variantsOf, array_flip($call)), $products->productMaps[$n], 'the products of the variants of the call, and only those');
        }
    }

    /**
     * @return list<string> $count distinct product ids
     */
    private static function productIds(int $count): array
    {
        return array_map(static fn (int $n): string => \sprintf('c0ffee00-0000-4000-8000-%012d', $n), range(1, $count));
    }

    /**
     * @param list<string> $productIds
     *
     * @return list<ProductOfferView>
     */
    private function offers(array $productIds, bool $withLowestPriorPrice = false): array
    {
        return new GetProductOffersHandler($this->products, $this->products, $this->products)(new GetProductOffers($productIds, $withLowestPriorPrice));
    }
}
