<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Query\CategoryFacet;
use App\Catalog\Application\Query\CategoryTreeCache;
use App\Catalog\Application\Query\GetProductFacets;
use App\Catalog\Application\Query\GetProductFacetsHandler;
use App\Catalog\Application\Query\ListingCategories;
use App\Catalog\Application\Query\ParameterFacet;
use App\Catalog\Application\Query\ProductFacets;
use App\Catalog\Application\Search\OptionFacet;
use App\Catalog\Application\Search\OptionValue;
use App\Catalog\Application\Search\PriceRange;
use App\Catalog\Application\Search\SearchFacets;
use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Category\CategoryId;
use App\Catalog\Domain\Category\CategoryName;
use App\Catalog\Domain\Category\CategoryNotFound;
use App\Catalog\Domain\Category\CategorySlug;
use App\Tests\Support\InMemory\InMemoryCategoryRepository;
use App\Tests\Support\InMemory\InMemoryCategoryTreeVersion;
use PHPUnit\Framework\TestCase;

final class GetProductFacetsHandlerTest extends TestCase
{
    private const string CATEGORY = '00000000-0000-4000-8000-0000000000a1';
    private const string RUNNING = '00000000-0000-4000-8000-0000000000a2';
    private const string TREKKING = '00000000-0000-4000-8000-0000000000a3';
    private const string GRANDCHILD = '00000000-0000-4000-8000-0000000000a4';
    private const string UNKNOWN = '00000000-0000-4000-8000-0000000000ff';

    private InMemoryCategoryRepository $categories;

    public function testUnknownCategoryIsNotFoundAndSearchIsNotCalled(): void
    {
        $search = new FakeProductSearch();

        try {
            $this->handle($search, new GetProductFacets(self::UNKNOWN));
            self::fail('Expected CategoryNotFound.');
        } catch (CategoryNotFound) {
            self::assertNull($search->lastCriteria);
        }
    }

    public function testTheCategoriesAreReadOnceAndTheIdIsCanonical(): void
    {
        $this->handle(new FakeProductSearch(), new GetProductFacets(strtoupper(self::RUNNING)));

        self::assertSame(1, $this->categories->reads);
    }

    public function testFiltersReachTheSearchAsCriteriaOnTheFirstPage(): void
    {
        $search = new FakeProductSearch();

        $this->handle($search, new GetProductFacets(
            null,
            phrase: 'buty',
            options: ['Kolor' => ['czarne']],
            priceMin: 10000,
            priceMax: 20000,
            availableOnly: true,
            brands: ['Nike'],
            parameters: ['Materiał' => ['skóra']],
        ));

        $criteria = $search->lastCriteria;
        self::assertNotNull($criteria);
        self::assertSame(1, $criteria->page);
        self::assertSame('buty', $criteria->phrase);
        self::assertSame(['Kolor' => ['czarne']], $criteria->options);
        self::assertSame(10000, $criteria->priceMin);
        self::assertSame(20000, $criteria->priceMax);
        self::assertTrue($criteria->availableOnly);
        self::assertSame(['Nike'], $criteria->brands);
        self::assertSame(['Materiał' => ['skóra']], $criteria->parameters);
    }

    public function testCategoryFacetCountsTheChildrenOfTheFilterCategoryInTreeOrder(): void
    {
        $search = new FakeProductSearch([], 5, new SearchFacets([self::TREKKING => 3, self::RUNNING => 2], [], null, 0));

        $facets = $this->handle($search, new GetProductFacets(self::CATEGORY));

        // Tree order is by name (Bieganie before Trekking), and the grandchild is not counted.
        self::assertSame([self::RUNNING, self::TREKKING], $search->lastCriteria?->facetCategoryIds);
        self::assertEquals([
            new CategoryFacet(self::RUNNING, 'Bieganie', 'bieganie', 'buty/bieganie', 2),
            new CategoryFacet(self::TREKKING, 'Trekking', 'trekking', 'buty/trekking', 3),
        ], $facets->categories);
    }

    public function testCategoryFacetOmitsCategoriesWithoutProducts(): void
    {
        $search = new FakeProductSearch([], 2, new SearchFacets([self::TREKKING => 2], [], null, 0));

        $facets = $this->handle($search, new GetProductFacets(self::CATEGORY));

        self::assertEquals([new CategoryFacet(self::TREKKING, 'Trekking', 'trekking', 'buty/trekking', 2)], $facets->categories);
    }

    public function testCategoryFacetWithoutAFilterCountsTheRoots(): void
    {
        $search = new FakeProductSearch([], 4, new SearchFacets([self::CATEGORY => 4], [], null, 0));

        $facets = $this->handle($search, new GetProductFacets(null));

        self::assertSame([self::CATEGORY], $search->lastCriteria?->facetCategoryIds);
        self::assertEquals([new CategoryFacet(self::CATEGORY, 'Buty', 'buty', 'buty', 4)], $facets->categories);
    }

    public function testLeafCategoryHasNothingToCount(): void
    {
        $search = new FakeProductSearch([], 1, SearchFacets::empty());

        $facets = $this->handle($search, new GetProductFacets(self::RUNNING));

        self::assertSame([], $search->lastCriteria?->facetCategoryIds);
        self::assertSame([], $facets->categories);
    }

    public function testOptionPriceAvailabilityBrandAndParameterFacetsAreHandedOn(): void
    {
        $options = [new OptionFacet('Kolor', [new OptionValue('czarne', 3), new OptionValue('biały', 0)])];
        $brands = [new OptionValue('Nike', 2), new OptionValue('Adidas', 0)];
        $parameters = [new OptionFacet('Materiał', [new OptionValue('skóra', 2)])];
        $search = new FakeProductSearch([], 3, new SearchFacets([], $options, new PriceRange(9900, 24900), 2, $brands, $parameters, 3, 3));

        $facets = $this->handle($search, new GetProductFacets(null));

        self::assertSame($options, $facets->options);
        self::assertEquals(new PriceRange(9900, 24900), $facets->price);
        self::assertSame(2, $facets->availableCount);
        self::assertSame([3, 3], [$facets->total, $facets->reachable]);
        self::assertSame($brands, $facets->brands);
        self::assertEquals([new ParameterFacet('Materiał', [new OptionValue('skóra', 2)])], $facets->parameters);
    }

    private function handle(FakeProductSearch $search, GetProductFacets $query): ProductFacets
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

        return (new GetProductFacetsHandler($search, new ListingCategories(new CategoryTreeCache($categories, new InMemoryCategoryTreeVersion()))))($query);
    }
}
