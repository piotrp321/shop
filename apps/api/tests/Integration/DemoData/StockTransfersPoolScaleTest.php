<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\DemoData\Copy\CopyWriter;
use App\DemoData\Orders\StockLoader;
use App\Tests\Support\Monotonic;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The transfers of the stock step pick their lines from a pool with one row for each variant with units, which on the
 * profile `server` has up to 30 million rows. A statement that reads the pool once for each of the 1200 candidates (or
 * for each of their lines) is invisible on the 6000 variants of the profile `small` and took about an hour there. Here
 * the pool has 200 000 rows, where such a statement takes two minutes and the step as it is takes about two seconds:
 * the limit is far from both, so a slower machine does not fail it.
 *
 * In the full suite autovacuum, after the rollbacks of the earlier tests, vacuums the tables of the stock while this test
 * holds 200 000 uncommitted rows in them and leaves the planner expecting empty tables. Whether a plan for an empty table
 * is slow depends on the pages earlier tests left (over a minute with them, seconds without), so the test does that vacuum
 * itself and checks the estimates the step leaves, which do not depend on them.
 */
final class StockTransfersPoolScaleTest extends KernelTestCase
{
    use RunsDemoDataSteps;

    private const int VARIANTS = 200_000;
    private const int LIMIT_SECONDS = 30;
    /** The tables the step before the transfers fills with a row for each variant and the transfers read. */
    private const array POOL_TABLES = ['inventory_stock_movement', 'inventory_warehouse_stock'];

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
        // What autovacuum does after the rollback of an earlier test of the suite left dead rows in these tables: a vacuum
        // of another session counts none of the uncommitted rows above and sets reltuples to 0 while their pages are
        // there, so the planner expects empty tables (StepsPlannerStatisticsTest). Without SKIP_LOCKED: an autovacuum of a
        // table at that moment is waited for (or cancelled by Postgres for blocking it), never a reason to skip the table.
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $connection->getParams();
        $other = DriverManager::getConnection($params, new DbalConfiguration());
        try {
            $other->executeStatement('VACUUM '.implode(', ', self::POOL_TABLES));
        } finally {
            $other->close();
        }
        foreach (self::POOL_TABLES as $table) {
            self::assertLessThan(intdiv(self::VARIANTS, 2), $this->estimatedRows($table), $table.': the vacuum of another session leaves the planner expecting an empty table.');
        }

        $method = new \ReflectionMethod(StockLoader::class, 'loadTransfers');
        $started = Monotonic::seconds();
        $result = $method->invoke(new StockLoader($connection, new CopyWriter($connection)), ['orders' => 0, 'start' => '2026-09-01 00:00:00+00', 'seed' => 'scale']);
        $seconds = Monotonic::seconds() - $started;

        self::assertSame([StockLoader::TRANSFERS], \array_slice((array) $result, 0, 1));
        self::assertLessThan(self::LIMIT_SECONDS, $seconds, \sprintf('The transfers of a pool of %d variants took %.1f s: a statement reads the whole pool for each candidate or line.', self::VARIANTS, $seconds));
        foreach (self::POOL_TABLES as $table) {
            self::assertGreaterThanOrEqual(intdiv(self::VARIANTS, 2), $this->estimatedRows($table), $table.': the step reads the rows of its transaction without an ANALYZE of them.');
        }
    }
}
