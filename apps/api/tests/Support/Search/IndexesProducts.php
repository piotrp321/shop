<?php

declare(strict_types=1);

namespace App\Tests\Support\Search;

use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Writes products of the database to the index of the tests (test_products) the way the application does and makes the
 * search see them. The index is not rolled back: a test that reads it filters by a category of its own.
 */
trait IndexesProducts
{
    abstract protected static function getContainer(): ContainerInterface;

    /**
     * @param list<string> $productIds
     */
    private function indexProducts(array $productIds): void
    {
        $container = self::getContainer();
        foreach ($productIds as $id) {
            ProductIndexOfTests::write($container, $id);
        }
        ProductIndexOfTests::refresh($container);
    }
}
