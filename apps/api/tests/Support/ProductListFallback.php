<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Catalog\Application\Port\BackofficeProductSource;
use App\Catalog\Application\Query\FallbackUsed;
use App\Catalog\Infrastructure\Persistence\Doctrine\DbalBackofficeProductSource;
use App\Catalog\Infrastructure\Persistence\Doctrine\PostgresFallbackSlots;
use App\Catalog\Infrastructure\Search\ElasticsearchBackofficeProductSource;
use App\Catalog\Infrastructure\Search\ElasticsearchClientFactory;
use App\Catalog\Infrastructure\Search\IndexFirstBackofficeProductSource;
use App\Catalog\Infrastructure\Search\ProductIndexDefinition;
use App\Shared\Infrastructure\Concurrency\ExecutionSlots;
use App\Tests\Support\Search\FaultingHttpClient;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Points the product list of the panel at the real source (the index first, the database after it) over an index that
 * fails the way a test says, so a functional test sees the answer of the fallback. The index is the one of the tests.
 */
final class ProductListFallback
{
    /**
     * @param string|null $fault one of the constants of {@see FaultingHttpClient}; null: the index answers
     */
    public static function over(ContainerInterface $container, ?string $fault, ?BackofficeProductSource $database = null): FaultingHttpClient
    {
        $factory = $container->get('test.'.ElasticsearchClientFactory::class);
        \assert($factory instanceof ElasticsearchClientFactory);
        $connection = $container->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $definition = $container->get(ProductIndexDefinition::class);
        \assert($definition instanceof ProductIndexDefinition);
        $database ??= $container->get(DbalBackofficeProductSource::class);
        \assert($database instanceof BackofficeProductSource);
        $used = $container->get(FallbackUsed::class);
        \assert($used instanceof FallbackUsed);
        $alias = $container->getParameter('app.search.alias');
        \assert(\is_string($alias));

        $slots = $container->get('app.search.execution_slots');
        \assert($slots instanceof ExecutionSlots);

        $http = new FaultingHttpClient($factory->httpClient(2.0), $fault);
        $source = new IndexFirstBackofficeProductSource(
            new ElasticsearchBackofficeProductSource($factory->createWith($http), $alias, $definition, $connection),
            $database,
            new PostgresFallbackSlots($connection),
            $used,
            new NullLogger(),
            $slots,
        );
        $switchable = $container->get(SwitchableBackofficeProductSource::class);
        \assert($switchable instanceof SwitchableBackofficeProductSource);
        $switchable->use($source);

        return $http;
    }
}
