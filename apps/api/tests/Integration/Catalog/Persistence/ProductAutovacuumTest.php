<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Persistence;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * catalog_product has its own thresholds of the autovacuum (docs/features/runtime-config/spec.md, "Postgres"): with the default 20% of
 * the rows a table of millions of products is vacuumed so late that its visibility map falls behind and the index-only scans read the
 * heap again.
 */
final class ProductAutovacuumTest extends KernelTestCase
{
    public function testTheProductTableIsVacuumedAndAnalysedAfterOnePercentOfItsRowsChange(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        $options = $connection->fetchOne("SELECT reloptions FROM pg_class WHERE oid = 'catalog_product'::regclass");

        self::assertSame(
            '{autovacuum_vacuum_scale_factor=0.01,autovacuum_vacuum_insert_scale_factor=0.01,autovacuum_analyze_scale_factor=0.01}',
            $options,
        );
    }
}
