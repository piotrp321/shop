<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory\Demo;

use App\Catalog\Application\Address\VariantKey;
use App\Catalog\Domain\Product\VariantValues;
use App\Catalog\Infrastructure\Demo\DemoCatalogDefinition;
use App\Catalog\Infrastructure\Demo\DemoCatalogExpander;
use App\Inventory\Application\Demo\DemoWarehouse;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Infrastructure\Demo\YamlDemoStockSource;
use PHPUnit\Framework\TestCase;

/**
 * Guards the real files: every demo variant of fixtures/catalog.yaml has a stock in fixtures/stock.yaml, and the
 * stocks are spread the way the demo and the e2e tests need.
 */
final class RealDemoStockTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../../../../fixtures';
    /** The product the e2e tests use as the one that is out of stock: every variant has none. */
    private const string OUT_OF_STOCK_PRODUCT = 'kajak-turystyczny-vilmar-rzeka-2';
    /** The variant of it the e2e test receives into. */
    private const string RECEIVED_VARIANT = 'kajak-turystyczny-vilmar-rzeka-2/zielony';
    /** The products of the e2e price change: a default variant with stock. */
    private const string DUMBBELLS_PREFIX = 'hantle-regulowane-';
    /** Prefixes of the keys of the products the e2e tests use (the header of fixtures/stock.yaml). */
    private const array E2E_PRODUCTS = [
        'kajak-turystyczny-vilmar-rzeka-2/', 'hantle-regulowane-', 'buty-szosowe-', 'buty-trailowe-', 'mata-', 'mapa-',
    ];

    /** @var array<string, int|null> variant key => quantity */
    private array $quantities = [];
    /** @var array<string, array<string, int>|null> variant key => units by warehouse id */
    private array $units = [];
    /** @var list<DemoWarehouse> */
    private array $warehouses = [];

    protected function setUp(): void
    {
        $stock = new YamlDemoStockSource(self::FIXTURES.'/stock.yaml')->load();
        $this->warehouses = $stock->warehouses();
        $catalog = new DemoCatalogExpander()->expand(DemoCatalogDefinition::fromFile(self::FIXTURES.'/catalog.yaml'), self::FIXTURES.'/images');
        foreach ($catalog->products as $product) {
            foreach ($product->variants as $variant) {
                $key = VariantKey::of($product->name, VariantValues::fromList($variant['values']));
                $this->quantities[$key] = $stock->quantityFor($key);
                $this->units[$key] = $stock->unitsFor($key);
            }
        }
    }

    public function testEveryDemoVariantHasAStock(): void
    {
        self::assertNotSame([], $this->quantities);
        self::assertSame([], array_keys(array_filter($this->quantities, static fn (?int $quantity): bool => null === $quantity)));
    }

    public function testMostVariantsHaveTwentyToFiftyAFewHaveTwoOrThreeAndAFewHaveNone(): void
    {
        $quantities = array_values(array_filter($this->quantities, static fn (?int $quantity): bool => null !== $quantity));
        $plenty = \count(array_filter($quantities, static fn (int $quantity): bool => $quantity >= 20 && $quantity <= 50));
        $low = \count(array_filter($quantities, static fn (int $quantity): bool => $quantity >= 2 && $quantity <= 3));
        $none = \count(array_filter($quantities, static fn (int $quantity): bool => 0 === $quantity));

        self::assertGreaterThan(\count($quantities) / 2, $plenty, 'most variants have 20-50 units');
        self::assertGreaterThanOrEqual(2, $low);
        self::assertLessThanOrEqual(10, $low);
        self::assertGreaterThanOrEqual(2, $none);
        self::assertLessThanOrEqual(10, $none);
        self::assertSame(\count($quantities), $plenty + $low + $none, 'no other quantities');
    }

    public function testEveryVariantOfTheKayakOfTheE2eTestsIsOutOfStock(): void
    {
        $variants = $this->variantsOf(self::OUT_OF_STOCK_PRODUCT);

        self::assertGreaterThanOrEqual(2, \count($variants));
        self::assertArrayHasKey(self::RECEIVED_VARIANT, $variants);
        self::assertSame([0], array_values(array_unique($variants)));
    }

    public function testADumbbellsProductHasStockInItsDefaultVariant(): void
    {
        $dumbbells = array_filter($this->quantities, static fn (?int $quantity, string $key): bool => str_starts_with($key, self::DUMBBELLS_PREFIX), \ARRAY_FILTER_USE_BOTH);

        self::assertNotSame([], $dumbbells);
        foreach (array_keys($dumbbells) as $key) {
            self::assertStringEndsWith('/standard', $key);
        }
        self::assertNotSame([], array_filter($dumbbells, static fn (?int $quantity): bool => null !== $quantity && $quantity > 0));
    }

    public function testAnotherProductHasVariantsWithAndWithoutStock(): void
    {
        $mixed = [];
        foreach ($this->quantities as $key => $quantity) {
            $mixed[explode('/', $key)[0]][] = $quantity;
        }
        $mixed = array_filter(
            $mixed,
            static fn (array $quantities, string $product): bool => self::OUT_OF_STOCK_PRODUCT !== $product
                && \in_array(0, $quantities, true)
                && [] !== array_filter($quantities, static fn (?int $quantity): bool => null !== $quantity && $quantity > 0),
            \ARRAY_FILTER_USE_BOTH,
        );

        self::assertNotSame([], $mixed);
    }

    /**
     * The demo shows the warehouses (docs/features/warehouses/spec.md, X1): two besides the main one, a variant with
     * units in two warehouses and one with units only outside the main one.
     */
    public function testTheDemoHasThreeWarehousesAndVariantsSplitAmongThem(): void
    {
        self::assertCount(2, $this->warehouses);
        /** @param array<string, int>|null $units */
        $stocked = static fn (?array $units): array => array_keys(array_filter($units ?? []));

        self::assertNotSame([], array_filter($this->units, static fn (?array $units): bool => \count($stocked($units)) >= 2), 'a variant in two warehouses');
        self::assertNotSame([], array_filter($this->units, static fn (?array $units): bool => [] !== $stocked($units) && !\in_array(Warehouse::MAIN_ID, $stocked($units), true)), 'a variant only outside the main warehouse');
    }

    /**
     * The e2e tests receive, correct, order and ship in the main warehouse only, so their products have nothing elsewhere.
     */
    public function testTheProductsOfTheE2eTestsAreOnlyInTheMainWarehouse(): void
    {
        foreach (self::E2E_PRODUCTS as $prefix) {
            $units = array_filter($this->units, static fn (?array $units, string $key): bool => str_starts_with($key, $prefix), \ARRAY_FILTER_USE_BOTH);
            self::assertNotSame([], $units, $prefix);
            foreach ($units as $key => $byWarehouse) {
                self::assertSame([Warehouse::MAIN_ID], array_keys($byWarehouse ?? []), $key);
            }
        }
    }

    /**
     * @return array<string, int|null> the variants of the product with their quantities
     */
    private function variantsOf(string $productSlug): array
    {
        return array_filter($this->quantities, static fn (?int $quantity, string $key): bool => str_starts_with($key, $productSlug.'/'), \ARRAY_FILTER_USE_BOTH);
    }
}
