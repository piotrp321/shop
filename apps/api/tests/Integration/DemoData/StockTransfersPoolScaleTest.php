<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\DemoData\Copy\CopyWriter;
use App\DemoData\Orders\StockLoader;
use App\Tests\Support\Monotonic;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The transfers of the stock step pick their lines from a pool with one row for each variant with units, which on the
 * profile `server` has up to 30 million rows. A statement that reads the pool once for each of the 1200 candidates (or
 * for each of their lines) is invisible on the 6000 variants of the profile `small` and took about an hour there. Here
 * the pool has 200 000 rows, where such a statement takes two minutes and the step as it is takes about two seconds:
 * the limit is far from both, so a slower machine does not fail it.
 */
final class StockTransfersPoolScaleTest extends KernelTestCase
{
    use RunsDemoDataSteps;

    private const int VARIANTS = 200_000;
    private const int LIMIT_SECONDS = 30;

    public function testTheTransfersOfAPoolOfTwoHundredThousandVariantsTakeSecondsNotMinutes(): void
    {
        $connection = $this->connection();
        $connection->executeStatement(
            "INSERT INTO inventory_warehouse (id, code, name, priority, version)
             SELECT CAST('0193a000-0000-7000-9000-' || lpad(CAST(g AS text), 12, '0') AS uuid), 'MAG-' || lpad(CAST(g AS text), 3, '0'), 'Magazyn ' || g, g, 1
             FROM generate_series(1, 100) AS g ON CONFLICT DO NOTHING",
        );
        // What the step before the transfers leaves in its temporary tables (never analyzed, as there): a variant with
        // its units in one warehouse, a receipt of them, and the stock of the warehouse.
        $connection->executeStatement('DROP TABLE IF EXISTS demo_stock_variant, demo_stock_place');
        $connection->executeStatement('CREATE TEMP TABLE demo_stock_variant AS SELECT md5(CAST(g AS text))::uuid AS variant_id FROM generate_series(1, '.self::VARIANTS.') AS g');
        $connection->executeStatement(
            "CREATE TEMP TABLE demo_stock_place AS
             SELECT variant_id, 1 + abs(hashtext(variant_id::text)) % 100 AS n, 1 + abs(hashtext(variant_id::text || 's')) % 40 AS share FROM demo_stock_variant",
        );
        $connection->executeStatement(
            "INSERT INTO inventory_stock_movement (id, variant_id, type, physical_delta, reserved_delta, physical_after, reserved_after, source, occurred_at, warehouse_id)
             SELECT md5(variant_id::text || 'm')::uuid, variant_id, 'receipt', share, 0, share, 0, 'seed', now(), CAST('0193a000-0000-7000-9000-' || lpad(CAST(n AS text), 12, '0') AS uuid) FROM demo_stock_place",
        );
        $connection->executeStatement(
            "INSERT INTO inventory_warehouse_stock (variant_id, warehouse_id, physical)
             SELECT variant_id, CAST('0193a000-0000-7000-9000-' || lpad(CAST(n AS text), 12, '0') AS uuid), share FROM demo_stock_place",
        );
        $connection->executeStatement('ANALYZE inventory_stock_movement');

        $method = new \ReflectionMethod(StockLoader::class, 'loadTransfers');
        $started = Monotonic::seconds();
        $result = $method->invoke(new StockLoader($connection, new CopyWriter($connection)), ['orders' => 0, 'start' => '2026-09-01 00:00:00+00', 'seed' => 'scale']);
        $seconds = Monotonic::seconds() - $started;

        self::assertSame([StockLoader::TRANSFERS], \array_slice((array) $result, 0, 1));
        self::assertLessThan(self::LIMIT_SECONDS, $seconds, \sprintf('The transfers of a pool of %d variants took %.1f s: a statement reads the whole pool for each candidate or line.', self::VARIANTS, $seconds));
    }
}
