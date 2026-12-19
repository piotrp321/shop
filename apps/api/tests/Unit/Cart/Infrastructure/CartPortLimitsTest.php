<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cart\Infrastructure;

use App\Cart\Application\Port\CartPrices;
use App\Cart\Application\Port\ProductCatalog;
use App\Cart\Application\Port\StockAvailability;
use App\Catalog\Application\Query\ListProductVariants;
use App\Inventory\Application\Query\GetStockLevels;
use App\Pricing\Application\Query\GetCurrentPrices;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * GetProductOffers splits a batch by the limits of Cart's ports, and their adapters pass a call on as one query of
 * the owning module: a limit of a port above the limit of that query would fail every batch that reaches it.
 */
final class CartPortLimitsTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int}>
     */
    public static function limits(): iterable
    {
        yield 'catalog' => [ProductCatalog::MAX_PRODUCTS, ListProductVariants::MAX_PRODUCTS];
        yield 'prices' => [CartPrices::MAX_PRICED_VARIANTS, GetCurrentPrices::MAX_VARIANTS];
        yield 'stock' => [StockAvailability::MAX_STOCKED_VARIANTS, GetStockLevels::MAX_VARIANTS];
    }

    #[DataProvider('limits')]
    public function testThePortLimitIsTheLimitOfTheQueryThatAnswersIt(int $port, int $query): void
    {
        self::assertSame($query, $port);
    }
}
