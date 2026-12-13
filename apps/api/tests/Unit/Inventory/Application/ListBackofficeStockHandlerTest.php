<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory\Application;

use App\Inventory\Application\Port\CategoryNotFound;
use App\Inventory\Application\Port\DirectoryProduct;
use App\Inventory\Application\Port\InvalidStockListCursor;
use App\Inventory\Application\Query\InvalidStockList;
use App\Inventory\Application\Query\ListBackofficeStock;
use App\Inventory\Application\Query\ListBackofficeStockHandler;
use App\Inventory\Application\Query\StockLevelCursor;
use App\Inventory\Application\Query\StockListItems;
use App\Inventory\Application\Query\StockListVariant;
use App\Inventory\Domain\Stock\AvailabilityLevel;
use App\Inventory\Domain\Stock\ProductId;
use App\Inventory\Domain\Warehouse\WarehouseNotFound;
use App\Tests\Unit\Inventory\InMemoryProductDirectory;
use App\Tests\Unit\Inventory\InMemoryStockItemRepository;
use App\Tests\Unit\Inventory\InMemoryStockLevelProducts;
use App\Tests\Unit\Inventory\StubTransitReader;
use App\Tests\Unit\Inventory\StubWarehouseDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListBackofficeStockHandlerTest extends TestCase
{
    private const string BOTTLE = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60';
    private const string BACKPACK = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a61';
    private const string GEL = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a62';

    // Variant ids are never the ids of their products.
    private const string IN_STOCK = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b01';
    private const string LOW_STOCK = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b02';
    private const string UNSTORED = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b03';
    private const string EMPTY_STORED = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b04';

    private const string WAREHOUSE = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c01';
    private const string OTHER_WAREHOUSE = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c02';

    private InMemoryStockItemRepository $stock;
    private StubWarehouseDirectory $warehouses;
    private StubTransitReader $transit;

    protected function setUp(): void
    {
        $this->stock = new InMemoryStockItemRepository();
        $this->stock->store(self::IN_STOCK, 10, 4, version: 7);
        $this->stock->store(self::LOW_STOCK, 9, 4, version: 2);
        $this->stock->store(self::EMPTY_STORED, 0, 0, version: 0);
        $this->warehouses = new StubWarehouseDirectory();
        $this->warehouses->warehouseIds = [self::WAREHOUSE, self::OTHER_WAREHOUSE];
        $this->transit = new StubTransitReader();
    }

    public function testPassesTheSortOfTheQueryToTheDirectoryAndNullWhenThereIsNone(): void
    {
        $directory = new InMemoryProductDirectory();

        $this->handler($directory)(new ListBackofficeStock(null, null, null, 25));
        $this->handler($directory)(new ListBackofficeStock(null, null, null, 25, '-updatedAt'));
        $this->handler($directory)(new ListBackofficeStock('plecak', null, null, 25, '-name'));

        self::assertSame([null, '-updatedAt', '-name'], $directory->sorts);
    }

    public function testListsTheProductsOfThePageWithTheirVariantsInOrderAndTheirStockAndTheCursorOfTheNextPage(): void
    {
        $directory = new InMemoryProductDirectory([$this->product(self::BACKPACK, 'Plecak'), $this->product(self::BOTTLE, 'Bidon')], 'next-cursor')
            ->withVariants(self::BACKPACK, [self::UNSTORED => 'czarny', self::IN_STOCK => 'zielony'])
            ->withVariants(self::BOTTLE, [self::LOW_STOCK => '']);

        $list = $this->handler($directory)(new ListBackofficeStock(null, null, null, 25));

        self::assertSame('next-cursor', $list->next);
        self::assertCount(2, $list->items);
        [$backpack, $bottle] = $list->items;
        self::assertSame([self::BACKPACK, 'Plecak'], [$backpack->productId, $backpack->name]);
        self::assertSame(
            [[self::UNSTORED, 'czarny', null], [self::IN_STOCK, 'zielony', 10]],
            array_map(static fn (StockListVariant $variant): array => [$variant->variantId, $variant->label, $variant->stock?->physical], $backpack->variants),
        );
        $in = $backpack->variants[1]->stock;
        self::assertNotNull($in);
        self::assertSame([10, 4, 6, 'in_stock', 7], [$in->physical, $in->reserved, $in->available, $in->level, $in->version]);
        self::assertSame([self::BOTTLE, 'Bidon'], [$bottle->productId, $bottle->name]);
        self::assertCount(1, $bottle->variants);
        self::assertSame([self::LOW_STOCK, ''], [$bottle->variants[0]->variantId, $bottle->variants[0]->label]);
        $low = $bottle->variants[0]->stock;
        self::assertNotNull($low);
        self::assertSame([9, 4, 5, 'low_stock', 2], [$low->physical, $low->reserved, $low->available, $low->level, $low->version]);
        self::assertEquals(new \DateTimeImmutable('2026-11-01 10:00:00+00:00'), $low->updatedAt);
    }

    public function testAVariantWithoutAStoredStockHasNoStock(): void
    {
        $directory = new InMemoryProductDirectory([$this->product(self::GEL, 'Żel')])->withVariants(self::GEL, [self::UNSTORED => '']);

        $list = $this->handler($directory)(new ListBackofficeStock(null, null, null, 25));

        self::assertNull($list->next);
        self::assertSame(self::UNSTORED, $list->items[0]->variants[0]->variantId);
        self::assertNull($list->items[0]->variants[0]->stock);
    }

    public function testAnEmptyStoredStockKeepsItsVersionSoThatACorrectionCanBeBasedOnIt(): void
    {
        $directory = new InMemoryProductDirectory([$this->product(self::GEL, 'Żel')])->withVariants(self::GEL, [self::EMPTY_STORED => '']);

        $list = $this->handler($directory)(new ListBackofficeStock(null, null, null, 25));

        $stock = $list->items[0]->variants[0]->stock;
        self::assertNotNull($stock);
        self::assertSame([0, 0, 0, 'out_of_stock', 0], [$stock->physical, $stock->reserved, $stock->available, $stock->level, $stock->version]);
        self::assertEquals(new \DateTimeImmutable('2026-11-01 10:00:00+00:00'), $stock->updatedAt);
    }

    public function testAProductCatalogHasNoVariantsForIsListedWithoutVariants(): void
    {
        $directory = new InMemoryProductDirectory([$this->product(self::GEL, 'Żel'), $this->product(self::BOTTLE, 'Bidon')])
            ->withVariants(self::BOTTLE, [self::LOW_STOCK => '']);

        $list = $this->handler($directory)(new ListBackofficeStock(null, null, null, 25));

        self::assertSame([self::GEL, 'Żel', []], [$list->items[0]->productId, $list->items[0]->name, $list->items[0]->variants]);
        self::assertSame([[self::LOW_STOCK]], $this->stock->manyReads);
    }

    public function testTheVariantsOfThePageAreReadWithOneCallAndTheirStocksWithOneCall(): void
    {
        $directory = new InMemoryProductDirectory([
            $this->product(self::BOTTLE, 'A'),
            $this->product(self::BACKPACK, 'B'),
        ])
            ->withVariants(self::BOTTLE, [self::LOW_STOCK => ''])
            ->withVariants(self::BACKPACK, [self::UNSTORED => 'czarny', self::IN_STOCK => 'zielony']);

        $this->handler($directory)(new ListBackofficeStock(null, null, null, 25));

        self::assertSame([[self::BOTTLE, self::BACKPACK]], $directory->variantRequests);
        self::assertSame([[self::LOW_STOCK, self::UNSTORED, self::IN_STOCK]], $this->stock->manyReads);
    }

    public function testAnEmptyPageReadsNoVariantsAndNoStocks(): void
    {
        $directory = new InMemoryProductDirectory();

        $list = $this->handler($directory)(new ListBackofficeStock('xyz', null, null, 25));

        self::assertSame([], $list->items);
        self::assertNull($list->next);
        self::assertSame([], $directory->variantRequests);
        self::assertSame([], $this->stock->manyReads);
    }

    public function testPassesTheFiltersTheCursorAndThePageSizeToTheDirectory(): void
    {
        $directory = new InMemoryProductDirectory();

        $this->handler($directory)(new ListBackofficeStock('bie', '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5aaa', 'cursor', 10));

        self::assertSame([['bie', '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5aaa', 'cursor', 10]], $directory->requests);
    }

    public function testAnUnknownCategoryIsNotSwallowed(): void
    {
        $missing = new InMemoryProductDirectory();
        $missing->categoryExists = false;

        try {
            $this->handler($missing)(new ListBackofficeStock(null, '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5aaa', null, 25));
            self::fail('Expected CategoryNotFound.');
        } catch (CategoryNotFound) {
            self::assertSame([], $this->stock->manyReads);
        }
    }

    public function testAnInvalidCursorIsNotSwallowed(): void
    {
        $invalid = new InMemoryProductDirectory();
        $invalid->cursorValid = false;
        $this->expectException(InvalidStockListCursor::class);

        $this->handler($invalid)(new ListBackofficeStock(null, null, 'garbage', 25));
    }

    public function testARowOfAListWithoutALevelNeverMatchesOne(): void
    {
        $directory = new InMemoryProductDirectory([$this->product(self::BOTTLE, 'Bidon')])->withVariants(self::BOTTLE, [self::EMPTY_STORED => '']);

        $list = $this->handler($directory)(new ListBackofficeStock(null, null, null, 25));

        self::assertFalse($list->items[0]->variants[0]->matchesLevel);
    }

    public function testALevelPagesTheProductsOfTheLevelByTheirIdsAndTakesTheirNamesAndVariantsFromTheDirectory(): void
    {
        $directory = new InMemoryProductDirectory([$this->product(self::GEL, 'Żel'), $this->product(self::BACKPACK, 'Plecak'), $this->product(self::BOTTLE, 'Bidon')])
            ->withVariants(self::BOTTLE, [self::LOW_STOCK => ''])
            ->withVariants(self::BACKPACK, [self::UNSTORED => 'czarny', self::EMPTY_STORED => 'zielony'])
            ->withVariants(self::GEL, [self::IN_STOCK => '']);
        $levels = new InMemoryStockLevelProducts()->with(AvailabilityLevel::OutOfStock, [self::GEL, self::BACKPACK]);

        $list = $this->handler($directory, $levels)(new ListBackofficeStock(null, null, null, 25, null, 'out_of_stock'));

        self::assertSame([[self::BACKPACK, 'Plecak'], [self::GEL, 'Żel']], array_map(static fn ($item): array => [$item->productId, $item->name], $list->items));
        self::assertSame([[self::UNSTORED, false], [self::EMPTY_STORED, true]], array_map(static fn (StockListVariant $variant): array => [$variant->variantId, $variant->matchesLevel], $list->items[0]->variants));
        self::assertSame([[self::IN_STOCK, false]], array_map(static fn (StockListVariant $variant): array => [$variant->variantId, $variant->matchesLevel], $list->items[1]->variants));
        self::assertNull($list->next);
        self::assertSame([], $directory->requests, 'the directory does not page a level');
        self::assertSame([[self::BACKPACK, self::GEL]], $directory->variantRequests);
    }

    public function testALevelMatchesOnTheLevelOfTheStoredStockOfEachVariant(): void
    {
        $directory = new InMemoryProductDirectory([$this->product(self::BOTTLE, 'Bidon')])->withVariants(self::BOTTLE, [self::LOW_STOCK => 'a', self::IN_STOCK => 'b', self::UNSTORED => 'c']);
        $levels = new InMemoryStockLevelProducts()->with(AvailabilityLevel::LowStock, [self::BOTTLE]);

        $list = $this->handler($directory, $levels)(new ListBackofficeStock(null, null, null, 25, null, 'low_stock'));

        self::assertSame([true, false, false], array_map(static fn (StockListVariant $variant): bool => $variant->matchesLevel, $list->items[0]->variants));
    }

    public function testALevelReadsOneProductMoreThanThePageAndHandsOutTheCursorAfterTheLastOfThePage(): void
    {
        $directory = new InMemoryProductDirectory([$this->product(self::BOTTLE, 'A'), $this->product(self::BACKPACK, 'B'), $this->product(self::GEL, 'C')]);
        $levels = new InMemoryStockLevelProducts()->with(AvailabilityLevel::OutOfStock, [self::BOTTLE, self::BACKPACK, self::GEL]);
        $handler = $this->handler($directory, $levels);

        $first = $handler(new ListBackofficeStock(null, null, null, 2, null, 'out_of_stock'));
        self::assertNotNull($first->next);
        $second = $handler(new ListBackofficeStock(null, null, $first->next, 2, null, 'out_of_stock'));

        self::assertSame(['out_of_stock', null, 3], $levels->pageRequests[0]);
        self::assertSame([self::BOTTLE, self::BACKPACK], array_map(static fn ($item): string => $item->productId, $first->items));
        self::assertSame(StockLevelCursor::after(AvailabilityLevel::OutOfStock, ProductId::fromString(self::BACKPACK))->encode(), $first->next);
        self::assertSame(['out_of_stock', self::BACKPACK, 3], $levels->pageRequests[1]);
        self::assertSame([self::GEL], array_map(static fn ($item): string => $item->productId, $second->items));
        self::assertNull($second->next);
    }

    public function testALevelCountsTheProductsOnTheFirstPageOnlyAndOnlyWhenThereIsANextOne(): void
    {
        $directory = new InMemoryProductDirectory([$this->product(self::BOTTLE, 'A'), $this->product(self::BACKPACK, 'B'), $this->product(self::GEL, 'C')]);
        $levels = new InMemoryStockLevelProducts()->with(AvailabilityLevel::OutOfStock, [self::BOTTLE, self::BACKPACK, self::GEL]);
        $handler = $this->handler($directory, $levels);

        $first = $handler(new ListBackofficeStock(null, null, null, 2, null, 'out_of_stock'));
        self::assertNotNull($first->next);
        $second = $handler(new ListBackofficeStock(null, null, $first->next, 2, null, 'out_of_stock'));
        $only = $handler(new ListBackofficeStock(null, null, null, 25, null, 'out_of_stock'));

        self::assertSame([3, false], [$first->total?->value, $first->total?->capped]);
        self::assertNull($second->total);
        self::assertSame([3, false], [$only->total?->value, $only->total?->capped]);
        self::assertSame(1, $levels->counts, 'a page that is the last needs no count');
    }

    public function testALevelWithNoProductsReadsNothingFromTheDirectory(): void
    {
        $directory = new InMemoryProductDirectory();

        $list = $this->handler($directory)(new ListBackofficeStock(null, null, null, 25, null, 'low_stock'));

        self::assertSame([], $list->items);
        self::assertNull($list->next);
        self::assertSame([0, false], [$list->total?->value, $list->total?->capped]);
        self::assertSame([], $directory->variantRequests);
        self::assertSame([], $this->stock->manyReads);
    }

    public function testAProductCatalogDoesNotHaveIsLeftOutOfTheLevelAndTheCursorStillLeadsOn(): void
    {
        $directory = new InMemoryProductDirectory([$this->product(self::GEL, 'Żel')])->withVariants(self::GEL, [self::EMPTY_STORED => '']);
        $levels = new InMemoryStockLevelProducts()->with(AvailabilityLevel::OutOfStock, [self::BOTTLE, self::BACKPACK, self::GEL]);

        $first = $this->handler($directory, $levels)(new ListBackofficeStock(null, null, null, 2, null, 'out_of_stock'));

        self::assertSame([], $first->items);
        self::assertSame(StockLevelCursor::after(AvailabilityLevel::OutOfStock, ProductId::fromString(self::BACKPACK))->encode(), $first->next);
    }

    /**
     * @return iterable<string, array{ListBackofficeStock}>
     */
    public static function rejectedLevelQueries(): iterable
    {
        yield 'with a term' => [new ListBackofficeStock('bidon', null, null, 25, null, 'out_of_stock')];
        yield 'with a category' => [new ListBackofficeStock(null, '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5aaa', null, 25, null, 'low_stock')];
        yield 'with a sort' => [new ListBackofficeStock(null, null, null, 25, '-name', 'out_of_stock')];
        yield 'an unknown level' => [new ListBackofficeStock(null, null, null, 25, null, 'sold_out')];
        yield 'the level that is not a filter' => [new ListBackofficeStock(null, null, null, 25, null, 'in_stock')];
    }

    #[DataProvider('rejectedLevelQueries')]
    public function testALevelExcludesTheSearchTheCategoryAndTheSortAndKnowsOnlyTheTwoLevels(ListBackofficeStock $query): void
    {
        $levels = new InMemoryStockLevelProducts();
        $directory = new InMemoryProductDirectory();

        try {
            $this->handler($directory, $levels)($query);
            self::fail('Expected InvalidStockList.');
        } catch (InvalidStockList) {
            self::assertSame([], $levels->pageRequests);
            self::assertSame([], $directory->requests);
        }
    }

    public function testACursorOfAnotherLevelOrOfTheNameListIsInvalid(): void
    {
        $levels = new InMemoryStockLevelProducts();
        $other = StockLevelCursor::after(AvailabilityLevel::LowStock, ProductId::fromString(self::BOTTLE))->encode();

        foreach ([$other, 'eyJzIjoibmFtZSIsInYiOiJQbGVjYWsiLCJpIjoiMDE5MmYwYzQtN2MxYS03YzRlLTlhNmUtM2YxZDJiNGM1YTYwIn0'] as $cursor) {
            try {
                $this->handler(new InMemoryProductDirectory(), $levels)(new ListBackofficeStock(null, null, $cursor, 25, null, 'out_of_stock'));
                self::fail('Expected InvalidStockListCursor.');
            } catch (InvalidStockListCursor) {
                self::assertSame([], $levels->pageRequests);
            }
        }
    }

    public function testAnUnknownProductIdGivesAnEmptyListWithAZeroTotal(): void
    {
        $list = $this->handler(new InMemoryProductDirectory())(new ListBackofficeStock(null, null, null, 25, null, null, '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60'));

        self::assertSame([], $list->items);
        self::assertNull($list->next);
        self::assertSame(0, $list->total?->value);
    }

    public function testAProductIdWithAFilterIsRefused(): void
    {
        $this->expectException(InvalidStockList::class);

        $this->handler(new InMemoryProductDirectory())(new ListBackofficeStock(null, null, null, 25, null, 'low_stock', '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60'));
    }

    public function testUnscopedTheVariantsCarryTheUnitsInTransitToAnyWarehouseAndNoWarehouseStock(): void
    {
        $this->transit->inTransit = [self::IN_STOCK => [self::WAREHOUSE => 3, self::OTHER_WAREHOUSE => 2]];
        $directory = new InMemoryProductDirectory([$this->product(self::BACKPACK, 'Plecak')])
            ->withVariants(self::BACKPACK, [self::IN_STOCK => 'zielony', self::UNSTORED => 'czarny']);

        $variants = $this->handler($directory)(new ListBackofficeStock(null, null, null, 25))->items[0]->variants;

        self::assertSame([[5, null], [0, null]], array_map(static fn (StockListVariant $v): array => [$v->inTransit, $v->inWarehouse], $variants));
    }

    public function testScopedToAWarehouseTheVariantsCarryItsPhysicalUnitsTheirLevelAndOnlyTheUnitsOnTheirWayToIt(): void
    {
        // The stock of all warehouses stays as it is: the reservations are of the variant (decision D7 B).
        $this->warehouses->units = [self::IN_STOCK => [self::WAREHOUSE => 4, self::OTHER_WAREHOUSE => 6], self::LOW_STOCK => [self::OTHER_WAREHOUSE => 9]];
        $this->transit->inTransit = [self::IN_STOCK => [self::WAREHOUSE => 3, self::OTHER_WAREHOUSE => 2]];
        $directory = new InMemoryProductDirectory([$this->product(self::BACKPACK, 'Plecak')])
            ->withVariants(self::BACKPACK, [self::IN_STOCK => 'zielony', self::LOW_STOCK => 'szary', self::UNSTORED => 'czarny']);

        $variants = $this->handler($directory)(new ListBackofficeStock(null, null, null, 25, warehouseId: self::WAREHOUSE))->items[0]->variants;

        self::assertSame(
            [[4, 'low_stock', 3, 10], [0, 'out_of_stock', 0, 9], [0, 'out_of_stock', 0, null]],
            array_map(static fn (StockListVariant $v): array => [$v->inWarehouse?->physical, $v->inWarehouse?->level, $v->inTransit, $v->stock?->physical], $variants),
        );
    }

    public function testAnUnknownWarehouseIsNotFoundAndALevelWithAWarehouseIsRefused(): void
    {
        try {
            $this->handler(new InMemoryProductDirectory())(new ListBackofficeStock(null, null, null, 25, warehouseId: '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c09'));
            self::fail('Expected WarehouseNotFound.');
        } catch (WarehouseNotFound) {
        }

        $this->expectException(InvalidStockList::class);
        $this->handler(new InMemoryProductDirectory())(new ListBackofficeStock(null, null, null, 25, level: 'low_stock', warehouseId: self::WAREHOUSE));
    }

    private function handler(InMemoryProductDirectory $directory, ?InMemoryStockLevelProducts $levels = null): ListBackofficeStockHandler
    {
        return new ListBackofficeStockHandler($directory, new StockListItems($this->stock, $this->warehouses, $this->transit), $levels ?? new InMemoryStockLevelProducts(), $this->warehouses);
    }

    private function product(string $id, string $name): DirectoryProduct
    {
        return new DirectoryProduct(ProductId::fromString($id), $name);
    }
}
