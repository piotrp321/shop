<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Image\ImageFormat;
use App\Catalog\Application\Image\ImageSize;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Query\CategoryTreeCache;
use App\Catalog\Application\Query\ListingCategories;
use App\Catalog\Application\Query\ListProducts;
use App\Catalog\Application\Query\ListProductsHandler;
use App\Catalog\Application\Query\ProductListItem;
use App\Catalog\Application\Query\ProductListItems;
use App\Catalog\Application\Query\ProductPage;
use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\ProductSort;
use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Category\CategoryId;
use App\Catalog\Domain\Category\CategoryName;
use App\Catalog\Domain\Category\CategoryNotFound;
use App\Catalog\Domain\Category\CategorySlug;
use App\Catalog\Domain\Product\ProductStatus;
use App\Tests\Support\InMemory\InMemoryCategoryRepository;
use App\Tests\Support\InMemory\InMemoryCategoryTreeVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListProductsHandlerTest extends TestCase
{
    private const string CATEGORY = '00000000-0000-4000-8000-0000000000a1';
    private const string RUNNING = '00000000-0000-4000-8000-0000000000a2';
    private const string TREKKING = '00000000-0000-4000-8000-0000000000a3';
    private const string GRANDCHILD = '00000000-0000-4000-8000-0000000000a4';
    private const string UNKNOWN = '00000000-0000-4000-8000-0000000000ff';

    private InMemoryCategoryRepository $categories;

    public function testUnknownCategoryIsNotFoundAndSearchIsNotCalled(): void
    {
        $search = new FakeProductSearch([self::document('Buty')], 1);

        try {
            $this->handle($search, new ListProducts(self::UNKNOWN, 1, 24));
            self::fail('Expected CategoryNotFound.');
        } catch (CategoryNotFound) {
            self::assertNull($search->lastCriteria);
        }
    }

    /**
     * The tree read for the category facet also decides whether the filter category exists: one read of the
     * categories per listing, with or without a filter.
     */
    #[DataProvider('categoryFilters')]
    public function testAListingReadsTheCategoriesOnce(?string $category): void
    {
        $this->handle(new FakeProductSearch([], 0), new ListProducts($category, 1, 24));

        self::assertSame(1, $this->categories->reads);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function categoryFilters(): iterable
    {
        yield 'without a filter' => [null];
        yield 'a root' => [self::CATEGORY];
        yield 'a leaf' => [self::GRANDCHILD];
        yield 'an upper case id' => [strtoupper(self::RUNNING)];
    }

    public function testMapsDocumentFieldsAndPageMetadata(): void
    {
        $search = new FakeProductSearch([self::document('Buty'), self::document('Czapka')], 412);

        $page = $this->handle($search, new ListProducts(self::CATEGORY, 3, 2));

        self::assertEquals(new ProductPage(
            [
                new ProductListItem('id-Buty', crc32('id-Buty'), 'Buty', 'buty', 'Short Buty', null),
                new ProductListItem('id-Czapka', crc32('id-Czapka'), 'Czapka', 'czapka', 'Short Czapka', null),
            ],
            3,
            2,
            412,
            206,
        ), $page);
        self::assertNotNull($search->lastCriteria);
        self::assertSame(self::CATEGORY, $search->lastCriteria->categoryId);
        self::assertSame(3, $search->lastCriteria->page);
        self::assertSame(2, $search->lastCriteria->perPage);
    }

    public function testAPageReadWithoutTheCountHasNeitherTheTotalNorThePageCount(): void
    {
        $search = new FakeProductSearch([self::document('Buty')], 412);

        $page = $this->handle($search, new ListProducts(self::CATEGORY, 3, 2, count: false));

        self::assertNull($page->total);
        self::assertNull($page->pageCount);
        self::assertSame(['id-Buty'], array_map(static fn (ProductListItem $item): string => $item->id, $page->items));
        self::assertFalse($search->lastCriteria?->count);
    }

    /**
     * @return iterable<string, array{int, int, int, int}> total, matches inside the window, perPage, expected pageCount
     */
    public static function pageCounts(): iterable
    {
        yield 'below the window, a part of the last page' => [7, 7, 5, 2];
        yield 'below the window, whole pages' => [10, 10, 5, 2];
        yield 'equal to the window' => [20, 20, 5, 4];
        yield 'above the window the window counts, total stays exact' => [10_000_000, 20, 5, 4];
        yield 'window that perPage does not divide' => [50, 20, 8, 3];
        yield 'one result' => [1, 1, 48, 1];
    }

    #[DataProvider('pageCounts')]
    public function testPageCountIsTheNumberOfPagesInsideTheResultWindow(int $total, int $reachable, int $perPage, int $expected): void
    {
        $page = $this->handle(new FakeProductSearch([], $total, reachable: $reachable), new ListProducts(null, 1, $perPage));

        self::assertSame($expected, $page->pageCount);
        self::assertSame($total, $page->total);
    }

    public function testSearchParametersReachTheSearchAsCriteria(): void
    {
        $search = new FakeProductSearch();

        $this->handle($search, new ListProducts(
            null,
            2,
            12,
            phrase: 'buty',
            options: ['Kolor' => ['czarne', 'biały'], 'Rozmiar' => ['42']],
            priceMin: 10000,
            priceMax: 20000,
            availableOnly: true,
            sort: ProductSort::PriceDesc,
            brands: ['Nike', 'Adidas'],
            parameters: ['Materiał' => ['skóra']],
        ));

        $criteria = $search->lastCriteria;
        self::assertNotNull($criteria);
        self::assertSame('buty', $criteria->phrase);
        self::assertSame(['Kolor' => ['czarne', 'biały'], 'Rozmiar' => ['42']], $criteria->options);
        self::assertSame(10000, $criteria->priceMin);
        self::assertSame(20000, $criteria->priceMax);
        self::assertTrue($criteria->availableOnly);
        self::assertSame(ProductSort::PriceDesc, $criteria->sort());
        self::assertSame(2, $criteria->page);
        self::assertSame(12, $criteria->perPage);
        self::assertSame(['Nike', 'Adidas'], $criteria->brands);
        self::assertSame(['Materiał' => ['skóra']], $criteria->parameters);
    }

    private function handle(FakeProductSearch $search, ListProducts $query): ProductPage
    {
        $this->categories = $categories = new InMemoryCategoryRepository();
        $root = Category::createRoot(CategoryId::fromString(self::CATEGORY), CategoryName::of('Buty'), new CategorySlug('buty'));
        $categories->save($root);
        // Saved in the reverse of the tree order on purpose.
        $trekking = Category::createChild(CategoryId::fromString(self::TREKKING), CategoryName::of('Trekking'), new CategorySlug('trekking'), $root);
        $running = Category::createChild(CategoryId::fromString(self::RUNNING), CategoryName::of('Bieganie'), new CategorySlug('bieganie'), $root);
        $categories->save($trekking);
        $categories->save($running);
        $categories->save(Category::createChild(CategoryId::fromString(self::GRANDCHILD), CategoryName::of('Górskie'), new CategorySlug('gorskie'), $trekking));

        return (new ListProductsHandler($search, new ProductListItems(new class implements ImageUrlGenerator {
            public function url(string $imageKey, ImageSize $size, int $width, ImageFormat $format): string
            {
                return \sprintf('https://img.test/%s/%d/%s', $format->value, $width, $imageKey);
            }
        }), new ListingCategories(new CategoryTreeCache($categories, new InMemoryCategoryTreeVersion()))))($query);
    }

    private static function document(string $name): ProductDocument
    {
        return new ProductDocument('id-'.$name, 1, $name, crc32('id-'.$name), 'Short '.$name, self::CATEGORY, self::CATEGORY, [self::CATEGORY], [self::CATEGORY], null, [], [], null, ProductStatus::Published);
    }
}
