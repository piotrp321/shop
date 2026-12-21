<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Persistence;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The stock and the price tables have their own autovacuum (docs/features/runtime-config/spec.md, "Postgres"): their updates
 * are never HOT, and with the default 20% of the rows (6 million) the visibility map falls behind and the index-only scans of
 * the offers read the heap.
 */
final class StockAndPriceAutovacuumTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function tables(): iterable
    {
        yield 'stock' => ['inventory_stock_item'];
        yield 'price' => ['pricing_variant_price'];
    }

    #[DataProvider('tables')]
    public function testTheTableIsVacuumedAfterATenthOfAPercentOfItsRowsAreDeadWithTheCleaningOfItsIndexes(string $table): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        $options = $connection->fetchOne('SELECT reloptions FROM pg_class WHERE oid = ?::regclass', [$table]);

        self::assertSame('{autovacuum_vacuum_scale_factor=0.001,vacuum_index_cleanup=on,autovacuum_vacuum_cost_delay=10}', $options);
    }
}
