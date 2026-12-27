<?php

declare(strict_types=1);

namespace App\Tests\Support\Search;

use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\ReindexOutcome;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Infrastructure\Search\ElasticsearchClientFactory;
use App\Tests\Support\Monotonic;
use PHPUnit\Framework\Assert;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Prepares products of the database in the index of the tests (test_products) the way the application does: a transient
 * failure, such as an Elasticsearch that answers later than the client of a single write waits (2 s), is repeated, as the
 * message of the application is (#1648). A permanent failure is not.
 */
final class ProductIndexOfTests
{
    /** Seconds after which a transient failure is no longer repeated. */
    private const float DEADLINE = 30.0;

    /**
     * Writes the product; the search sees it only after refresh().
     */
    public static function write(ContainerInterface $container, string $productId): void
    {
        $indexing = $container->get(ProductIndexing::class);
        \assert($indexing instanceof ProductIndexing);
        $deadline = Monotonic::seconds() + self::DEADLINE;
        while (true) {
            try {
                Assert::assertSame(ReindexOutcome::Indexed, $indexing->reindex($productId));

                return;
            } catch (SearchUnavailable $failure) {
                if (Monotonic::seconds() >= $deadline) {
                    throw $failure;
                }
                usleep(100_000);
            }
        }
    }

    public static function refresh(ContainerInterface $container): void
    {
        $clients = $container->get('test.'.ElasticsearchClientFactory::class);
        \assert($clients instanceof ElasticsearchClientFactory);
        $alias = $container->getParameter('app.search.alias');
        \assert(\is_string($alias));
        $clients->create(self::DEADLINE)->indices()->refresh(['index' => $alias]);
    }
}
