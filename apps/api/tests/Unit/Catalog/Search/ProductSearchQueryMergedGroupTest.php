<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Search;

use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Infrastructure\Search\ProductSearchQuery;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ProductSearchQueryMergedGroupTest extends TestCase
{
    #[Test]
    public function tokens_brands_and_parameters_of_the_same_conditions_are_one_search(): void
    {
        $query = new ProductSearchQuery(new ProductSearchCriteria(1, 24, categoryId: 'c1'));
        $searches = $query->facetSearches();

        self::assertCount(1, $query->groups);
        // One search of the group, then the lowest and the highest price.
        self::assertCount(3, $searches);
        $aggs = $searches[0][1]['aggs'];
        self::assertIsArray($aggs);
        self::assertSame(['tokens', 'brands', 'attrs'], array_keys($aggs));
    }
}
