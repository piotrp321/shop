<?php

declare(strict_types=1);

namespace App\Tests\Support\Search;

use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\ReindexOutcome;
use App\Catalog\Infrastructure\Search\ElasticsearchClientFactory;
use PHPUnit\Framework\Assert;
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
        $indexing = $container->get(ProductIndexing::class);
        \assert($indexing instanceof ProductIndexing);
        foreach ($productIds as $id) {
            Assert::assertSame(ReindexOutcome::Indexed, $indexing->reindex($id));
        }
        $clients = $container->get('test.'.ElasticsearchClientFactory::class);
        \assert($clients instanceof ElasticsearchClientFactory);
        $alias = $container->getParameter('app.search.alias');
        \assert(\is_string($alias));
        $clients->create(5.0)->indices()->refresh(['index' => $alias]);
    }
}
